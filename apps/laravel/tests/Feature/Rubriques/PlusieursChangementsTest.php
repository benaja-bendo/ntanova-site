<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** Plusieurs demandes d'une même école : seul un changement du même élément les oppose. */
beforeEach(function () {
    $this->jour = ContenuRubrique::jour();
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'centre', 'public_number' => 610050, 'city' => 'Pointe-Noire']);
    CampusCycle::factory()->for($this->site)->create();
    $groupe = fn (string $code, string $titre): array => ['code' => $code, 'title' => $titre, 'starts_on' => null, 'ends_on' => null,
        'slots' => [], 'checked_on' => $this->jour, 'full' => false];
    $this->formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Art oratoire', 'public_code' => 'art-oratoire',
        'sessions' => [$groupe('lundi', 'Groupe du lundi'), $groupe('jeudi', 'Groupe du jeudi')]]);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();

    $this->rubrique = fn (string $section, array $champs, ?SchoolMembership $mandat = null, ?Campus $site = null): CampusSectionProposal => app(ProposerRubrique::class)
        ->enregistrer(($mandat ?? $this->mandat)->user, ($site ?? $this->site)->id, $section, ($mandat ?? $this->mandat)->id, $champs);
    $this->mot = fn (string $texte, mixed ...$suite): CampusSectionProposal => ($this->rubrique)('mot_direction', ['statement_body' => $texte, 'statement_stated_on' => $this->jour], ...$suite);
    $this->offre = function (string $operation, array $champs, ?string $groupe = null): ProgramProposal {
        $action = app(ProposerFormation::class);
        $dossier = $action->ouvrir($this->mandat->user, $this->site->fresh('institution'), $this->mandat, $operation, $operation === 'creer' ? null : $this->formation->id, $groupe, null);
        $apercu = $action->apercu($dossier, ['preuve' => $action->formulaire($dossier), 'date' => $this->jour] + $champs);

        return $action->envoyer($this->mandat->user, $dossier, $apercu['preuve']);
    };
    $this->geste = function (Model $item, string $geste, array $champs = [], ?int $revision = null): TestResponse {
        $famille = $item instanceof ProgramProposal ? 'formations' : 'rubriques';
        $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));

        return $this->from(route('admin.'.$famille.'.index'))->post(
            route('admin.'.$famille.($geste === 'publier' ? '.publier' : '.agir'), [$item->campus_id, $item]),
            ['geste' => $geste, 'revision' => $revision ?? $item->fresh()->revision] + $champs,
        );
    };
    $this->mettreEnLigne = function (Model $item): void {
        ($this->geste)($item, 'approuver')->assertRedirect()->assertSessionHasNoErrors();
        ($this->geste)($item, 'publier')->assertRedirect()->assertSessionHasNoErrors();
        expect($item->fresh()->status)->toBe('diffusee');
    };
    $this->maPage = fn (): TestResponse => $this->actingAs($this->mandat->user)->get(route('ecole.page.hub', $this->site->public_number))->assertOk();
    // Le texte d'une seule carte du suivi des formations, vue par l'administration.
    $this->carte = function (ProgramProposal $item): string {
        $this->flushSession();
        $page = $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))->get(route('admin.formations.site', $this->site))->assertOk();
        $carte = HTMLDocument::createFromString(str_replace('<', ' <', $page->getContent()), LIBXML_NOERROR)->getElementById('demande-'.$item->id);

        return preg_replace('/\s+/u', ' ', $carte->textContent);
    };
});

test('publier une demande laisse accepter, préciser, refuser et publier toutes les autres', function () {
    $mot = ($this->mot)('Bienvenue au centre.');
    $equipements = ($this->rubrique)('equipements', ['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'present']]]);
    $lieu = ($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare']);
    $offre = ($this->offre)('corriger', ['titre' => 'Art oratoire', 'cycle' => 'autre_formation', 'rythmes' => ['soir'], 'duree' => '3', 'unite' => 'mois']);

    ($this->geste)($mot, 'approuver')->assertSessionHasNoErrors();
    ($this->geste)($mot, 'publier')->assertSessionHasNoErrors();
    $this->get(route('admin.formations.site', $this->site))->assertOk()->assertSeeText('Accepter')->assertDontSeeText('depuis cette demande');
    ($this->mettreEnLigne)($offre);
    ($this->geste)($equipements, 'preciser', ['message' => 'Depuis quand ?'])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->mandat->user)->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $equipements]), [
        'geste' => 'repondre', 'revision' => 2, 'message' => 'Depuis lundi.', 'confirmation' => 1,
    ])->assertRedirect()->assertSessionHasNoErrors();
    ($this->geste)($equipements, 'refuser', ['message' => 'Photo du robinet attendue.'])->assertRedirect()->assertSessionHasNoErrors();
    ($this->mettreEnLigne)($lieu);
    ($this->maPage)()->assertSeeText('Demande refusée')->assertSeeText('Photo du robinet attendue.')
        ->assertSee(route('ecole.page.rubrique', [$this->site->public_number, 'equipements']).'?reprendre='.$equipements->id.'#formulaire-rubrique', false);

    // Le double appui sur la première publication reste sans effet, même après les deux autres.
    ($this->geste)($mot, 'publier', revision: $mot->fresh()->revision - 1)->assertRedirect()->assertSessionHasNoErrors();
    $site = $this->site->fresh();
    expect($equipements->fresh()->status)->toBe('refusee')->and($site->page_version)->toBe(3)
        ->and($site->statement_body)->toBe('Bienvenue au centre.')->and($site->landmark)->toBe('Face à la gare')
        ->and($site->facts ?? [])->toBe([])->and($this->formation->fresh()->duration)->toBe(3.0);
});

test('deux demandes sur le même élément s’opposent : la demande dépassée ne laisse que le refus', function () {
    $premier = ($this->mot)('Premier mot.');
    $second = ($this->mot)('Second mot.');
    $troisieme = ($this->mot)('Troisième mot.');
    $quatrieme = ($this->mot)('Quatrième mot.');
    ($this->geste)($troisieme, 'approuver')->assertSessionHasNoErrors();
    ($this->geste)($quatrieme, 'preciser', ['message' => 'Est-ce le bon ?'])->assertSessionHasNoErrors();
    ($this->geste)($quatrieme, 'refuser', ['message' => 'Trop tôt.'])->assertStatus(409);
    ($this->mettreEnLigne)($premier);

    ($this->geste)($second, 'approuver')->assertSessionHasErrors('conflit');
    ($this->geste)($troisieme, 'publier')->assertSessionHasErrors('conflit');
    expect(session('errors')->first('conflit'))->toStartWith('Rien n’a été publié. « Mot de la direction » a changé sur la page depuis cette demande. Aujourd’hui sur la page : « Premier mot. »');
    // Le temps de lire : un appui collé au précédent ne publierait pas.
    $this->travel(4)->seconds();
    // Depuis un écran resté ouvert, le message se lit une fois, et dit que rien n'a paru ; la demande garde seulement les gestes possibles.
    $place = ['retour' => 'a-traiter', 'filtre' => 'publier', 'demande' => 'rubriques.'.$troisieme->id];
    $retour = $this->post(route('admin.rubriques.publier', [$this->site, $troisieme] + $place), ['revision' => $troisieme->fresh()->revision])->assertRedirect();
    $page = html_entity_decode(strip_tags($this->get($retour->headers->get('Location'))->assertOk()->getContent()), ENT_QUOTES);
    expect(substr_count($page, 'a changé sur la page depuis cette demande'))->toBe(1)->and(substr_count($page, 'Rien n’a été publié.'))->toBe(1)
        ->and(substr_count($page, 'Refuse cette demande.'))->toBe(1);
    expect($second->fresh()->status)->toBe('envoyee')->and($troisieme->fresh()->status)->toBe('acceptee')
        ->and($this->site->fresh()->statement_body)->toBe('Premier mot.');

    $this->flushSession();
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))
        ->get(route('admin.rubriques.site', [$this->site, 'mot_direction']))->assertOk()
        ->assertSeeText('« Mot de la direction » a changé sur la page depuis cette demande. Aujourd’hui sur la page : « Premier mot. »')
        ->assertSee('value="refuser"', false)->assertDontSee('value="preciser"', false)
        ->assertDontSee('value="approuver"', false)->assertDontSeeText('Publier')
        ->assertSeeText('Refuse cette demande.')->assertDontSeeText('Demander une précision');
    $this->actingAs($this->mandat->user)->get(route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']))->assertOk()
        ->assertSeeText('Votre demande est dépassée. Pour garder votre version, envoyez-en une nouvelle.')->assertDontSeeText('NTanova va vous répondre');

    // Une question ne mènerait nulle part non plus : ni à relire, ni déjà acceptée.
    foreach ([$second, $troisieme] as $item) {
        ($this->geste)($item, 'preciser', ['message' => 'Lequel garder ?'])->assertSessionHasErrors('conflit');
        expect(session('errors')->first('conflit'))->toEndWith('Refuse cette demande.')->and($item->fresh()->status)->not->toBe('precision');
    }

    // La question posée avant : y répondre ne mènerait nulle part, l'école est conduite au formulaire.
    $rubrique = route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']);
    $this->actingAs($this->mandat->user)->get($rubrique)->assertOk()->assertSeeText('Est-ce le bon ?')
        ->assertSee('href="'.$rubrique.'#formulaire-rubrique"', false)->assertSeeText('Envoyer une nouvelle demande')->assertDontSee('value="repondre"', false);
    $this->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $quatrieme]), [
        'geste' => 'repondre', 'revision' => 2, 'message' => 'Le premier.', 'confirmation' => 1,
    ])->assertSessionHasErrors('conflit');
    expect(session('errors')->first('conflit'))->toStartWith('« Mot de la direction » a changé sur la page depuis cette demande.')
        ->toEndWith('Votre demande est dépassée. Pour garder votre version, envoyez-en une nouvelle.')
        ->and($quatrieme->fresh()->status)->toBe('precision')->and($quatrieme->fresh()->revision)->toBe(2);
    // Déjà acceptée ou en attente d'une réponse, une demande dépassée se refuse directement.
    foreach ([$second, $troisieme, $quatrieme] as $item) {
        ($this->geste)($item, 'refuser', ['message' => 'Déjà remplacé.'])->assertSessionHasNoErrors();
        expect($item->fresh()->status)->toBe('refusee');
    }
});

test('une demande envoyée avant cette règle est jugée sur les publications du même élément', function () {
    $ancienne = function (CampusSectionProposal $item): CampusSectionProposal {
        $item->forceFill(['payload' => collect($item->payload)->except(ElementRubrique::AVANT)->all()])->save();

        return $item;
    };
    $lieu = $ancienne(($this->rubrique)('localisation', ['city' => 'Pointe-Noire', 'landmark' => 'Face à la gare']));
    $mot = $ancienne(($this->mot)('Mot en attente.'));
    ($this->mettreEnLigne)(($this->mot)('Mot publié.'));

    ($this->geste)($mot, 'approuver')->assertSessionHasErrors('conflit');
    ($this->mettreEnLigne)($lieu);
});

test('le conflit suit la ligne, la photo ou le mot commun visés', function () {
    Storage::fake('local');
    $annee = fn (string $annee, string $lieu): CampusSectionProposal => ($this->rubrique)('admissions', ['school_year' => $annee, 'declared_on' => $this->jour, 'where_to_apply' => $lieu]);
    [$a, $b, $c] = [$annee('2026-2027', 'Bureau A'), $annee('2027-2028', 'Bureau B'), $annee('2026-2027', 'Bureau C')];
    ($this->mettreEnLigne)($a);
    ($this->mettreEnLigne)($b);
    ($this->geste)($c, 'approuver')->assertSessionHasErrors(['conflit' => '« Admissions 2026-2027 » a changé sur la page depuis cette demande. Aujourd’hui sur la page : Bureau A. Refuse cette demande.']);

    $photo = fn (string $genre): CampusSectionProposal => app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->site->id, 'photos', $this->mandat->id,
        ['kind' => $genre, 'controle_personnes' => '1'], creerImageTest());
    [$couverture, $galerie, $autreGalerie, $autreCouverture] = [$photo('cover'), $photo('gallery'), $photo('gallery'), $photo('cover')];
    ($this->mettreEnLigne)($couverture);
    ($this->mettreEnLigne)($galerie);
    ($this->mettreEnLigne)($autreGalerie);
    ($this->geste)($autreCouverture, 'approuver')->assertSessionHasErrors('conflit');

    // Le mot est commun aux sites : publié depuis l'un, il oppose la demande restée sur l'autre.
    $annexe = Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['public_slug' => 'annexe', 'public_number' => 610051]);
    $direction = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $surAnnexe = ($this->mot)('Vu depuis l’annexe.', $direction, $annexe);
    ($this->mettreEnLigne)(($this->mot)('Vu depuis le centre.', $direction));
    ($this->geste)($surAnnexe, 'approuver')->assertSessionHasErrors('conflit');
});

test('deux groupes d’une même formation passent tous les deux, le même groupe non', function () {
    $seance = fn (string $titre, int $jour): array => ['groupe' => $titre, 'etat' => 'inconnu', 'seances' => [['jour' => $jour, 'debut' => '18:00', 'fin' => '19:00']]];
    $lundi = ($this->offre)('modifier_groupe', $seance('Lundi à 18 h', 1), 'lundi');
    $jeudi = ($this->offre)('modifier_groupe', $seance('Jeudi à 18 h', 4), 'jeudi');
    $encoreLundi = ($this->offre)('retirer_groupe', ['motif' => 'Plus de salle'], 'lundi');
    $titre = ($this->offre)('corriger', ['titre' => 'Prise de parole', 'cycle' => 'autre_formation', 'rythmes' => ['soir']]);
    $retrait = ($this->offre)('retirer', ['motif' => 'Fin du cours']);

    // Chaque carte nomme son groupe et ne montre que lui, même après la publication d'un autre.
    foreach ([
        [$lundi, ['Modifier le groupe « Groupe du lundi »', 'Art oratoire', 'Lundi Aujourd’hui sur la page Non renseigné Proposé 18 h 00 à 19 h 00'], '/(du jeudi|Jeudi)/'],
        [$jeudi, ['Modifier le groupe « Groupe du jeudi »', 'Art oratoire', 'Jeudi Aujourd’hui sur la page Non renseigné Proposé 18 h 00 à 19 h 00'], '/(du lundi|Lundi)/'],
        [$titre, ['Corriger la formation', 'Prise de parole'], '/(du lundi|du jeudi|Lundi à|Jeudi à)/'],
    ] as [$item, $presents, $absents]) {
        expect(($this->carte)($item))->toContain(...$presents)->not->toMatch($absents);
        ($this->mettreEnLigne)($item);
        // Ce que le constat relira : la version réellement en ligne.
        expect(ContenuFormation::edition($this->formation->fresh()) == $item->fresh()->payload['apres'])->toBeTrue()
            ->and($item->fresh()->base_revision + 1)->toBe($this->formation->fresh()->revision);
    }
    expect($this->formation->fresh()->title)->toBe('Prise de parole')
        ->and(array_column($this->formation->fresh()->sessions, 'title'))->toBe(['Lundi à 18 h', 'Jeudi à 18 h']);

    expect(($this->carte)($encoreLundi))->toContain('Retirer le groupe « Groupe du lundi »', 'ne figurera plus sur la page')->not->toContain('Jeudi à');

    ($this->geste)($encoreLundi, 'approuver')->assertSessionHasErrors('conflit');
    ($this->geste)($retrait, 'approuver')->assertSessionHasErrors('conflit');
    $this->flushSession();
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))
        ->get(route('admin.formations.site', $this->site))->assertOk()
        ->assertSeeText('« Groupe du lundi » a changé')->assertSeeText('Lundi à 18 h')->assertDontSeeText('Accepter');
    ($this->geste)($encoreLundi, 'preciser', ['message' => 'Toujours d’accord ?'])->assertSessionHasErrors('conflit');
    expect(($this->carte)($encoreLundi))->toContain('Refuse cette demande.', 'Refuser')->not->toContain('Demander une précision');
    ($this->geste)($encoreLundi, 'refuser', ['message' => 'Le groupe continue.'])->assertSessionHasNoErrors();
});

test('une formation ou un groupe se compare champ par champ, une séance en moins comprise', function () {
    $seance = fn (int $jour, string $debut, string $fin): array => ['jour' => $jour, 'debut' => $debut, 'fin' => $fin];
    $lundi = $seance(1, '18:00', '19:00');
    ($this->mettreEnLigne)(($this->offre)('modifier_groupe', ['groupe' => 'Groupe du lundi', 'etat' => 'inconnu', 'fin' => '2027-06-30',
        'seances' => [$lundi, $seance(2, '18:00', '19:00'), $seance(3, '08:00', '09:00'), $seance(3, '15:00', '16:00')]], 'lundi'));
    $groupe = ($this->offre)('modifier_groupe', ['groupe' => 'Groupe du lundi', 'etat' => 'complet', 'seances' => [$lundi, $seance(3, '08:00', '09:00')]], 'lundi');
    $titre = ($this->offre)('corriger', ['titre' => 'Prise de parole', 'cycle' => 'autre_formation', 'rythmes' => ['soir'], 'duree' => '3', 'unite' => 'mois', 'emetteur' => 'Institut']);
    $retrait = ($this->offre)('retirer_groupe', ['motif' => 'Plus de salle'], 'jeudi');
    $attendus = [
        [$groupe, ['Mardi Aujourd’hui sur la page 18 h 00 à 19 h 00 Proposé Ne figurera plus sur la page', 'Mercredi Aujourd’hui sur la page 08 h 00 à 09 h 00 15 h 00 à 16 h 00 Proposé 08 h 00 à 09 h 00',
            'Date de fin Aujourd’hui sur la page 30 juin 2027 Proposé Ne figurera plus', 'Places Aujourd’hui sur la page À confirmer Proposé Groupe complet'], '/Lundi|Nom du groupe|Date de début|Avant la modification/'],
        [$titre, ['Nom de la formation Aujourd’hui sur la page Art oratoire Proposé Prise de parole', 'Durée Aujourd’hui sur la page Non renseigné Proposé 3 mois', 'Diplôme délivré par'], '/Niveau proposé|Groupe du|Avant la modification/'],
        [$retrait, ['Le groupe « Groupe du jeudi » ne figurera plus sur la page.', 'Motif privé Plus de salle'], '/Aujourd’hui sur la page/'],
    ];
    foreach ($attendus as [$item, $mots, $absents]) {
        expect(($this->carte)($item))->toContain(...$mots)->not->toMatch($absents);
    }

    // L'école lit la même chose, et une demande décidée garde la page d'alors.
    $ecole = route('ecole.page.formations', $this->site->public_number);
    $this->actingAs($this->mandat->user)->get($ecole)->assertOk()->assertSeeText('Ne figurera plus sur la page')->assertSeeText('Prise de parole');
    ($this->geste)($groupe, 'preciser', ['message' => 'Et le mardi ?'])->assertSessionHasNoErrors();
    ($this->mettreEnLigne)(($this->offre)('modifier_groupe', ['groupe' => 'Lundi seulement', 'etat' => 'inconnu', 'seances' => [$lundi]], 'lundi'));
    expect(($this->carte)($groupe))->toContain('Nom du groupe Aujourd’hui sur la page Lundi seulement Proposé Groupe du lundi');

    // Dépassée, elle ne se répond plus : le lien ouvre le formulaire du même groupe.
    $this->flushSession();
    $formulaire = route('ecole.page.formations.preparer', [$this->site->public_number, 'modifier_groupe', $this->formation, 'lundi']);
    $this->actingAs($this->mandat->user)->get($ecole)->assertOk()->assertSeeText('Et le mardi ?')
        ->assertSee('href="'.$formulaire.'"', false)->assertSeeText('Envoyer une nouvelle demande')->assertDontSee('value="repondre"', false);
    $this->get($formulaire)->assertOk();
    $this->post(route('ecole.page.formations.agir', [$this->site->public_number, $groupe]), ['geste' => 'repondre', 'revision' => 2, 'message' => 'Oui.', 'confirmation' => 1])->assertSessionHasErrors('conflit');
    expect(session('errors')->first('conflit'))->toEndWith('Votre demande est dépassée. Pour garder votre version, envoyez-en une nouvelle.')
        ->and($groupe->fresh()->status)->toBe('precision');
    ($this->geste)($groupe, 'refuser', ['message' => 'Déjà remplacé.'])->assertSessionHasNoErrors();
    expect(($this->carte)($groupe))->toContain('Sur la page à l’envoi 18 h 00 à 19 h 00')->not->toContain('Lundi seulement');
});

test('une question en préparation se reprend après une autre publication', function () {
    $relecteur = agentInterne('relecteur');
    $action = app(ProposerFormation::class);
    $dossier = $action->ouvrir($relecteur, $this->site->fresh('institution'), null, 'modifier_groupe', $this->formation->id, 'lundi', null);
    $demande = $action->demander($relecteur, $dossier, ['preuve' => $action->formulaire($dossier), 'manque' => 'horaires', 'origine' => 'relecture', 'question' => 'Quelle heure ?', 'suivi' => $this->jour]);
    ($this->mettreEnLigne)(($this->offre)('ajouter_groupe', ['groupe' => 'Samedi', 'etat' => 'inconnu']));

    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur));
    $suivi = route('admin.formations.agir', [$this->site, $demande]);
    $this->post($suivi, ['geste' => 'contacter', 'revision' => 1, 'date' => $this->jour, 'canal' => 'appel', 'effectue' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $this->post($suivi, ['geste' => 'recueillir', 'revision' => 2, 'date' => $this->jour, 'reponse' => 'À 18 h', 'origine_confirmee' => 1])->assertSessionHasNoErrors()->assertRedirect();
    $this->get(route('admin.formations.completer', [$this->site, $demande]))->assertOk();
    $dossier = $action->ouvrir($relecteur, $this->site->fresh('institution'), null, 'modifier_groupe', $this->formation->id, 'lundi', $demande->fresh());
    $apercu = $action->apercu($dossier, ['preuve' => $action->formulaire($dossier), 'date' => $this->jour, 'groupe' => 'Lundi à 18 h', 'etat' => 'inconnu']);
    $action->envoyer($relecteur, $dossier, $apercu['preuve']);
    $this->actingAs($this->mandat->user)->post(route('ecole.page.formations.agir', [$this->site->public_number, $demande]), ['geste' => 'confirmer', 'revision' => $demande->fresh()->revision])
        ->assertRedirect()->assertSessionHasNoErrors();
    // Le temps de lire : un appui collé au précédent ne publierait pas.
    $this->travel(4)->seconds();
    ($this->geste)($demande, 'publier')->assertRedirect()->assertSessionHasNoErrors();
    expect(array_column($this->formation->fresh()->sessions, 'title'))->toBe(['Lundi à 18 h', 'Groupe du jeudi', 'Samedi']);
});

test('la seconde décision sur une même demande dit qu’elle est déjà traitée', function () {
    foreach ([($this->mot)('Bienvenue.'), ($this->offre)('ajouter_groupe', ['groupe' => 'Samedi', 'etat' => 'inconnu'])] as $item) {
        ($this->geste)($item, 'refuser', ['message' => 'Pas encore.'], 1)->assertSessionHasNoErrors();
        ($this->geste)($item, 'approuver', [], 1)->assertRedirect()
            ->assertSessionHasErrors(['demande' => 'Cette demande a déjà été traitée. Son état actuel : Refusée. Rien d’autre n’a été enregistré.']);
        expect($item->fresh()->status)->toBe('refusee');
    }

    // Ma page le dit pour la rubrique, la formation et l'accord, jusqu'à la demande suivante de la même carte.
    // Chaque raison s'y lit une seule fois, dans « Vos demandes » ; la ligne de la rubrique dit seulement qu'il y a un refus.
    PublicationAgreement::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->mandat->id])->clore($this->agent, 'refuse', 'Numéro à vérifier.');
    expect(substr_count(($this->maPage)()->assertSeeText('Numéro à vérifier.')->getContent(), 'Pas encore.'))->toBe(2);
    $this->travel(1)->minutes();
    ($this->mot)('Bienvenue à tous.');
    expect(substr_count(($this->maPage)()->getContent(), 'Pas encore.'))->toBe(1);
});
