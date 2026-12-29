<?php

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Une école change ses horaires autant de fois qu'il faut : seul un changement des horaires oppose une demande d'horaires. */
beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'marche', 'public_number' => 610070, 'city' => 'Ouesso', 'shifts' => ['matin']]);
    CampusCycle::factory()->for($this->site)->create();
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();
    $this->url = route('horaires.fiche', [$this->mandat, $this->site]);

    $this->envoyer = fn (array $horaires, ?string $envoi = null, ?SchoolMembership $mandat = null, ?int $version = null): TestResponse => $this->actingAs(($mandat ?? $this->mandat)->user)
        ->from(route('horaires.fiche', [$mandat ?? $this->mandat, $this->site]))
        ->post(route('horaires.fiche', [$mandat ?? $this->mandat, $this->site]), ['geste' => 'envoyer', 'horaires' => $horaires,
            'version' => $version ?? $this->site->fresh()->page_version, 'envoi' => $envoi ?? (string) Str::uuid()]);
    $this->demander = function (array $horaires): PageProposal {
        ($this->envoyer)($horaires)->assertRedirect()->assertSessionHasNoErrors();

        return PageProposal::query()->where('status', 'envoyee')->sole();
    };
    $this->reagir = fn (PageProposal $item, string $geste, ?string $message = null): TestResponse => $this->actingAs($this->mandat->user)->from($this->url)
        ->post(route('horaires.reagir', [$this->mandat, $this->site, $item]), ['geste' => $geste, 'revision' => $item->fresh()->revision, 'message' => $message]);
    $this->decider = function (PageProposal $item, string $geste, ?string $message = null, ?int $revision = null): TestResponse {
        $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))->from(route('admin.relecture'));

        return $this->post(route($geste === 'publier' ? 'admin.publication.publier' : 'admin.relecture.agir', $item),
            ['geste' => $geste, 'revision' => $revision ?? $item->fresh()->revision, 'message' => $message]);
    };
    $this->mettreEnLigne = function (PageProposal $item): void {
        ($this->decider)($item, 'approuver')->assertRedirect()->assertSessionHasNoErrors();
        ($this->decider)($item, 'publier')->assertRedirect()->assertSessionHasNoErrors();
        expect($item->fresh()->status)->toBe('diffusee')->and($this->site->fresh()->shifts)->toBe($item->shifts);
    };
    $this->rubrique = function (string $section, array $champs): CampusSectionProposal {
        $item = app(ProposerRubrique::class)->enregistrer($this->mandat->user, $this->site->id, $section, $this->mandat->id, $champs);
        app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);

        return $item;
    };
    $this->publierRubrique = fn (CampusSectionProposal $item) => app(PublierRubrique::class)->handle($this->agent, $this->site->id, $item->id, 2);
    $this->mot = fn (): CampusSectionProposal => ($this->rubrique)('mot_direction', ['statement_body' => 'Bienvenue.', 'statement_stated_on' => ContenuRubrique::jour()]);
    // Le formulaire interne de NTanova porte encore les horaires, et l'école confirme. Le sien ne les porte jamais.
    $this->champsEnseignement = fn (array $suite): array => ['cycles' => [$this->site->cycles()->value('cycle')], 'curriculum_note' => 'Programme officiel.', 'declared_on' => ContenuRubrique::jour()] + $suite;
    $this->enseignement = function (array $horaires): CampusSectionProposal {
        $item = app(ProposerRubrique::class)->enregistrer(agentInterne(), $this->site->id, 'enseignement', null, ($this->champsEnseignement)(['shifts' => $horaires, 'source_reference' => 'Appel de la direction']));
        app(SuivreRubrique::class)->agir($this->mandat->user, $this->site->id, $item->id, $this->mandat->id, ['geste' => 'confirmer', 'revision' => 1]);

        return $item;
    };
    $this->constater = function (): void {
        $this->flushSession();
        $adresse = '/ecoles/marche-610070/';
        $html = $this->get($adresse)->assertOk()->getContent();
        config(['app.url' => 'http://127.0.0.1:8120']);
        Http::preventStrayRequests();
        Http::fake(['http://127.0.0.1:8120'.$adresse => Http::response($html)]);
        $this->artisan('pages:constater');
    };
    $this->relecture = function (): TestResponse {
        $this->flushSession();

        return $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))->get(route('admin.relecture'))->assertOk();
    };
});

test('une autre rubrique publiée avant les horaires ne bloque aucun geste', function () {
    $horaires = ($this->demander)(['matin', 'soir']);
    ($this->publierRubrique)(($this->mot)());

    ($this->relecture)()->assertSeeText('Aujourd’hui sur la page')->assertSeeText('Le matin seulement')->assertSeeText('Proposé')
        ->assertSeeText('Le matin · Le soir')->assertDontSeeText('a changé sur la page');
    ($this->decider)($horaires, 'preciser', 'Tous les jours ?')->assertRedirect()->assertSessionHasNoErrors();
    ($this->reagir)($horaires, 'repondre', 'Oui.')->assertRedirect()->assertSessionHasNoErrors();
    ($this->mettreEnLigne)($horaires);

    // Le double appui reste sans effet, même après une autre publication.
    ($this->publierRubrique)(($this->rubrique)('localisation', ['city' => 'Ouesso', 'landmark' => 'Face au marché']));
    ($this->decider)($horaires, 'publier', revision: $horaires->fresh()->revision - 1)->assertRedirect()->assertSessionHasNoErrors();
    expect($this->site->fresh()->page_version)->toBe(3);
});

test('une demande d’horaires en attente ne bloque ni une rubrique, ni l’enseignement, ni une formation', function () {
    $horaires = ($this->demander)(['soir']);
    ($this->publierRubrique)(($this->mot)());
    ($this->publierRubrique)(($this->enseignement)(['matin']));

    $action = app(ProposerFormation::class);
    $dossier = $action->ouvrir($this->mandat->user, $this->site->fresh('institution'), $this->mandat, 'creer', null, null, null);
    $apercu = $action->apercu($dossier, ['preuve' => $action->formulaire($dossier), 'titre' => 'Couture', 'cycle' => $this->site->cycles()->value('cycle'),
        'rythmes' => ['soir'], 'duree' => '3', 'unite' => 'mois', 'date' => ContenuFormation::jour()]);
    $offre = $action->envoyer($this->mandat->user, $dossier, $apercu['preuve']);
    app(SuivreFormation::class)->agir($this->agent, $this->site->id, $offre->id, null, ['geste' => 'approuver', 'revision' => $offre->fresh()->revision]);
    app(PublierFormation::class)->handle($this->agent, $this->site->id, $offre->id, $offre->fresh()->revision);

    ($this->mettreEnLigne)($horaires);
    expect($this->site->fresh()->page_version)->toBe(4);
});

test('deux changements d’horaires se suivent sans attendre la vérification du premier', function (string $etat) {
    $premier = ($this->demander)(['soir']);
    ($this->mettreEnLigne)($premier);
    $premier->refresh()->forceFill(['status' => $etat])->save();

    $this->actingAs($this->mandat->user)->get($this->url)->assertOk()->assertSee('Voir le résumé');
    $second = ($this->demander)(['journee']);
    expect($premier->fresh()->status)->toBe($etat);
    ($this->mettreEnLigne)($second);
    expect($premier->fresh()->status)->toBe('remplacee');
    $this->actingAs($this->mandat->user)->get(route('ecole.page.historique', $this->site->public_number))->assertOk()
        ->assertSeeText('Toute la journée')->assertSeeText('Remplacée ou retirée');

    ($this->constater)();
    expect($second->fresh()->status)->toBe('constatee')->and($premier->fresh()->status)->toBe('remplacee');
})->with(['diffusee', 'echec', 'constatee']);

test('le constat accepte une page plus récente si les horaires attendus y sont', function () {
    $horaires = ($this->demander)(['soir']);
    ($this->mettreEnLigne)($horaires);
    ($this->publierRubrique)(($this->mot)());
    ($this->constater)();
    expect($horaires->fresh()->status)->toBe('constatee');
});

test('une question posée avant que la page change ne se répond plus', function () {
    $horaires = ($this->demander)(['journee']);
    $enseignement = ($this->enseignement)(['soir']);
    ($this->decider)($horaires, 'preciser', 'Lesquels garder ?')->assertSessionHasNoErrors();
    ($this->publierRubrique)($enseignement);
    ($this->reagir)($horaires, 'repondre', 'Les miens.')->assertSessionHasErrors('conflit');
    $this->actingAs($this->mandat->user)->get($this->url)->assertSeeText('Votre demande est dépassée.')->assertDontSee('value="repondre"', false);
    ($this->decider)($horaires, 'refuser', 'La page a changé.')->assertSessionHasNoErrors();
    expect($horaires->fresh()->status)->toBe('refusee');
});

test('des horaires vraiment changés entre-temps opposent la demande, sans la laisser sans issue', function () {
    $horaires = ($this->demander)(['journee']);
    $enseignement = ($this->enseignement)(['soir']);
    ($this->decider)($horaires, 'approuver')->assertSessionHasNoErrors();
    ($this->publierRubrique)($enseignement);

    $message = '« Horaires » a changé sur la page depuis cette demande. Aujourd’hui sur la page : Le soir.';
    ($this->decider)($horaires, 'publier')->assertSessionHasErrors('conflit');
    ($this->relecture)()->assertSeeText($message)->assertSee('value="refuser"', false)->assertDontSee('value="preciser"', false)
        ->assertDontSee('value="approuver"', false)->assertDontSeeText('Publier');
    ($this->decider)($horaires, 'preciser', 'Lesquels garder ?')->assertSessionHasErrors('conflit');
    expect($horaires->fresh()->status)->toBe('acceptee');
    $this->actingAs($this->mandat->user)->get($this->url)->assertSeeText($message)->assertSeeText('Votre demande est dépassée.')
        ->assertDontSee('value="repondre"', false)->assertSee('value="retirer"', false)->assertSee('Voir le résumé');

    // La nouvelle demande prend la place de celle qui est dépassée.
    $nouvelle = ($this->demander)(['journee']);
    expect($horaires->fresh()->status)->toBe('remplacee');
    ($this->mettreEnLigne)($nouvelle);
    ($this->publierRubrique)(($this->enseignement)(['matin']));
    expect($nouvelle->fresh()->status)->toBe('remplacee');
});

test('chaque état en cours se retire, se refuse et laisse envoyer les mêmes horaires de nouveau', function (array $gestes, string $fin) {
    $envoi = (string) Str::uuid();
    ($this->envoyer)(['soir'], $envoi)->assertSessionHasNoErrors();
    $item = PageProposal::sole();
    foreach ($gestes as $geste) {
        ($this->decider)($item, $geste, 'Un message.')->assertSessionHasNoErrors();
    }
    ($this->publierRubrique)(($this->mot)());
    ($fin === 'retirer' ? ($this->reagir)($item, 'retirer') : ($this->decider)($item, 'refuser', 'Un motif.'))->assertRedirect()->assertSessionHasNoErrors();
    expect($item->fresh()->status)->toBe($fin === 'retirer' ? 'retiree' : 'refusee');

    // Le même formulaire renvoyé ne recrée rien et ne le laisse pas croire.
    ($this->envoyer)(['soir'], $envoi, version: 0)->assertSessionHasErrors('demande');
    ($this->mettreEnLigne)(($this->demander)(['soir']));
})->with(['envoyée' => [[]], 'précision demandée' => [['preciser']], 'acceptée' => [['approuver']], 'acceptée puis précisée' => [['approuver', 'preciser']]])
    ->with(['retirer', 'refuser']);

test('un second envoi et une décision déjà prise se disent avec des mots', function () {
    $item = ($this->demander)(['soir']);
    ($this->envoyer)(['journee'])->assertSessionHasErrors(['horaires' => 'Des horaires attendent déjà une décision. Retirez cette demande pour en envoyer une autre.']);
    $collegue = SchoolMembership::factory()->gestionnaire($this->site)->create();
    ($this->envoyer)(['journee'], mandat: $collegue)->assertSessionHasErrors('horaires');
    $this->get(route('horaires.fiche', [$collegue, $this->site]))->assertOk()->assertSeeText('Une autre personne de votre équipe a envoyé cette demande')
        ->assertDontSee('value="retirer"', false)->assertDontSee('Voir le résumé');
    ($this->decider)($item, 'approuver')->assertSessionHasNoErrors();
    ($this->decider)($item, 'refuser', 'Trop tard.', 1)->assertSessionHasErrors('demande');
    ($this->reagir)($item, 'retirer')->assertSessionHasNoErrors();
    ($this->decider)($item, 'publier', revision: 2)->assertSessionHasErrors('demande');
    expect($item->fresh()->status)->toBe('retiree')->and($this->site->fresh()->shifts)->toBe(['matin']);
});

test('une demande envoyée avant cette règle est jugée sur les horaires publiés depuis', function () {
    $ancienne = ($this->demander)(['journee']);
    $ancienne->forceFill(['shifts_before' => null])->save();
    ($this->publierRubrique)(($this->mot)());
    ($this->relecture)()->assertDontSeeText('a changé sur la page');
    ($this->publierRubrique)(($this->enseignement)(['soir']));
    ($this->relecture)()->assertSeeText('« Horaires » a changé');
    ($this->decider)($ancienne, 'refuser', 'Dépassée.')->assertSessionHasNoErrors();
});

test('l’école change ses horaires directement depuis Cycles, langues et horaires', function () {
    $page = route('ecole.page.rubrique', [$this->site->public_number, 'cycles-langues-horaires']);
    $this->actingAs($this->mandat->user)->get($page)->assertOk()
        ->assertSeeText('Le matin')->assertSee('name="shifts[]"', false)->assertSeeText('Aucune demande en cours');
    ($this->demander)(['matin', 'soir']);
    $this->get($page)->assertOk()->assertSeeText('Le matin · Le soir')->assertSeeText('Envoyée à NTanova')
        ->assertDontSeeText('Aucune demande en cours');
    $this->get(route('ecole.page.hub', $this->site->public_number))->assertSeeText('Horaires')->assertDontSeeText('Horaires généraux');

    $this->flushSession();
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))->get(route('admin.rubriques.site', [$this->site, 'enseignement']))
        ->assertOk()->assertSee('name="shifts[]"', false)->assertSeeText('À relire')->assertDontSeeText('Aucune proposition');
});

test('une demande d’école sur Cycles, langues et horaires valide les horaires transmis et laisse intacts ceux non envoyés', function () {
    // Horaires invalides refusés par la validation
    $this->actingAs($this->mandat->user)->post(route('ecole.page.rubrique.enregistrer', [$this->site->public_number, 'cycles-langues-horaires']),
        ($this->champsEnseignement)(['teaching_languages' => ['fr'], 'shifts' => ['minuit']]))->assertSessionHasErrors('shifts.0');
    $this->post(route('ecole.page.rubrique.enregistrer', [$this->site->public_number, 'cycles-langues-horaires']),
        ($this->champsEnseignement)(['teaching_languages' => ['fr'], 'shifts' => 'journee']))->assertSessionHasErrors('shifts');

    // Sans clé « shifts », les horaires existants ne sont pas écrasés
    $horaires = ($this->demander)(['soir']);
    $this->post(route('ecole.page.rubrique.enregistrer', [$this->site->public_number, 'cycles-langues-horaires']),
        ($this->champsEnseignement)(['teaching_languages' => ['fr']]))->assertRedirect()->assertSessionHasNoErrors();
    $rubrique = CampusSectionProposal::sole();
    expect($rubrique->payload['apres'])->not->toHaveKey('shifts')->and($rubrique->payload['element_avant'])->not->toHaveKey('shifts');

    ($this->mettreEnLigne)($horaires);
    app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $rubrique->id, null, ['geste' => 'approuver', 'revision' => 1]);
    ($this->publierRubrique)($rubrique);
    $site = $this->site->fresh();
    expect($site->shifts)->toBe(['soir'])->and($site->shifts_source)->toBe('ecole')->and($site->teaching_languages)->toBe(['fr'])
        ->and($horaires->fresh()->status)->toBe('diffusee');
    ($this->constater)();
    expect($rubrique->fresh()->status)->toBe('constatee')->and($horaires->fresh()->status)->toBe('constatee');
});

test('une demande d’horaires ancienne ne s’oppose pas à une rubrique d’école publiée sans horaires', function () {
    $ancienne = ($this->demander)(['journee']);
    $ancienne->forceFill(['shifts_before' => null])->save();
    ($this->publierRubrique)(($this->rubrique)('enseignement', ($this->champsEnseignement)([])));
    ($this->mettreEnLigne)($ancienne);
});

test('une ancienne demande d’école qui porte des horaires se lit, se publie, s’oppose et se constate comme avant', function (bool $conflit) {
    $item = ($this->rubrique)('enseignement', ($this->champsEnseignement)([]));
    $contenu = $item->fresh()->payload;
    $contenu['apres']['shifts'] = ['soir'];
    $contenu['element_avant']['shifts'] = ['matin'];
    $item->fresh()->forceFill(['payload' => $contenu])->save();
    $lire = fn (): TestResponse => $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))
        ->get(route('admin.rubriques.site', [$this->site, 'enseignement']))->assertOk()->assertSee('<h4>Horaires</h4>', false)->assertSeeText('Le soir');
    $lire()->assertDontSeeText('a changé sur la page');
    if ($conflit) {
        ($this->mettreEnLigne)(($this->demander)(['journee']));
        $this->flushSession();
        $lire()->assertSeeText('« Cycles, langues et horaires » a changé sur la page');

        return;
    }
    ($this->publierRubrique)($item);
    expect($this->site->fresh()->shifts)->toBe(['soir']);
    ($this->constater)();
    expect($item->fresh()->status)->toBe('constatee');
})->with([false, true]);

test('publier les horaires d’un brouillon clôt la première publication préparée', function () {
    $this->site->forceFill(['publication' => 'brouillon'])->save();
    $preparation = (new CampusPublicationProposal)->forceFill(['campus_id' => $this->site->id, 'institution_id' => $this->site->institution_id,
        'author_id' => $this->agent->id, 'source_origin' => 'fondateur', 'source_label' => 'Relevé fictif', 'scope_note' => 'Page seule', 'reason' => 'Essai',
        'base_version' => 0, 'revision' => 1, 'status' => 'preparee', 'snapshot' => []]);
    $preparation->save();
    ($this->mettreEnLigne)(($this->demander)(['soir']));
    expect($preparation->fresh()->status)->toBe('remplacee');
});

test('l’école touche ses moments et relit une phrase avant d’envoyer ; rien n’est choisi à sa place', function () {
    $this->site->forceFill(['shifts' => []])->save();
    $page = HTMLDocument::createFromString($this->actingAs($this->mandat->user)->get($this->url)->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->querySelectorAll('.jours input[name="horaires[]"]')->length)->toBe(4)->and($page->querySelectorAll('.jours input[checked]')->length)->toBe(0);

    $envoi = $page->querySelector('[name=envoi]')->getAttribute('value');
    $version = $page->querySelector('input[name=version]')->getAttribute('value');
    $this->post($this->url, ['geste' => 'apercu', 'version' => $version, 'envoi' => $envoi, 'horaires' => ['soir', 'matin', 'apres_midi']])->assertOk()
        ->assertSeeText('Les cours ont lieu le matin, l’après-midi et le soir.')->assertDontSeeText('comprend déjà');
    // « Toute la journée » contient le matin : l'école le relit, et reste libre de dire qu'une partie des cours s'arrête à midi.
    $this->post($this->url, ['geste' => 'apercu', 'version' => $version, 'envoi' => $envoi, 'horaires' => ['matin', 'journee', 'soir']])->assertOk()
        ->assertSeeText('Les cours ont lieu toute la journée et le soir. Certains cours ont lieu seulement le matin.')
        ->assertSeeText('« Toute la journée » comprend déjà le matin et l’après-midi.');
    $this->from($this->url)->post($this->url, ['geste' => 'apercu', 'version' => $version, 'envoi' => $envoi])->assertRedirect($this->url);
    $page = HTMLDocument::createFromString($this->get($this->url)->getContent(), LIBXML_NOERROR);
    expect(array_map(fn ($e) => trim($e->textContent), iterator_to_array($page->querySelectorAll('main .erreur'))))->toBe(['Choisissez au moins un horaire.'])
        ->and(PageProposal::count())->toBe(0);
});
