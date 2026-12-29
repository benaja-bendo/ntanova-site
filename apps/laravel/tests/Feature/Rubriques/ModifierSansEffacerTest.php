<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Modifier une rubrique : ce que personne n'a touché reste sur la page, et un envoi refusé garde ce qui a été écrit. */
beforeEach(function () {
    $this->jour = ContenuRubrique::jour();
    $fait = fn (string $cle, string $libelle, string $etat, string $source = 'ecole', ?string $note = null): array => [
        'key' => $cle, 'label' => $libelle, 'value' => $etat, 'source' => $source, 'observed_on' => '2026-10-05', 'note' => $note,
    ];
    // Une fiche reprise de l'ancien site : « oui », un équipement nommé librement, une position plus fine que six chiffres, un type inconnu.
    $this->site = Campus::factory()->publiee()->enRelecture()->create([
        'public_slug' => 'palmiers', 'public_number' => 610110, 'label' => 'Centre', 'city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Derrière le marché',
        'latitude' => -4.262123456, 'longitude' => 15.262123456, 'position_source' => 'relais',
        'teaching_languages' => ['fr'], 'languages_source' => 'ecole', 'languages_declared_on' => '2026-10-05',
        'shifts' => ['matin', 'soir'], 'shifts_source' => 'ecole', 'shifts_declared_on' => '2026-10-05', 'curriculum_note' => "Programme officiel.\nAnglais dès le CP.",
        'facts' => [$fait('eau', 'Eau', 'present', note: 'Un forage'), $fait('informatique', 'Salle informatique', 'oui', note: 'Six postes'), $fait('autre', 'Piscine', 'present'), $fait('cloture', 'Clôture', 'present', 'terrain')],
        'show_openings_public' => true, 'openings' => [
            ['cycle' => 'primaire', 'level_label' => 'CM1', 'state' => 'disponibles', 'detail' => null, 'said_on' => '2026-10-05', 'expires_on' => '2027-06-30'],
            ['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'detail' => 'Deux places', 'said_on' => '2026-10-05', 'expires_on' => '2027-06-30'],
            ['cycle' => 'college', 'level_label' => '6e', 'state' => 'complet', 'said_on' => '2026-09-01', 'expires_on' => '2026-11-30'],
        ],
        'class_sizes' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'band' => '20_a_34', 'said_on' => '2026-10-05']],
        'admissions' => [['school_year' => '2026-2027', 'where_to_apply' => 'Secrétariat', 'on_site_only' => true, 'declared_on' => '2026-10-05', 'documents' => ['Acte de naissance', 'Deux photos'],
            'steps' => [['step' => 'dossiers', 'starts_on' => '2026-08-01', 'ends_on' => '2026-09-15', 'label' => null], ['step' => 'rentree', 'starts_on' => '2027-01-11', 'ends_on' => null, 'label' => 'Rentrée de janvier']]]],
    ]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'college']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();

    $this->withSession(preuveDeSecondFacteur($this->agent));
    $this->entrer = fn (bool $ecole = true) => $this->actingAs($ecole ? $this->mandat->user : $this->agent);
    $this->ouvrir = fn (string $rubrique, bool $ecole = true, array $suite = []): TestResponse => ($this->entrer)($ecole)
        ->get(AdressesEcole::rubrique($this->site, $rubrique, $ecole ? $this->mandat : null).($suite === [] ? '' : '?'.Arr::query($suite)))->assertOk();
    $this->envoyer = fn (string $rubrique, array $saisie, bool $ecole = true): TestResponse => ($this->entrer)($ecole)
        ->post(AdressesEcole::rubriqueEnregistrer($this->site, $rubrique, $ecole ? $this->mandat : null), $saisie);
    $this->publier = function (): void {
        $item = CampusSectionProposal::query()->where('status', 'envoyee')->sole();
        app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);
        app(PublierRubrique::class)->handle($this->agent, $this->site->id, $item->id, 2);
        $this->site->refresh();
    };
    $this->formulaire = fn (TestResponse $page): Element => HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('form[aria-labelledby=formulaire-rubrique]');
    // Ce qu'un navigateur enverrait du formulaire tel qu'il s'affiche.
    $this->saisie = function (TestResponse $page): array {
        $paires = [];
        foreach (($this->formulaire)($page)->querySelectorAll('input:not([type=file]), select, textarea') as $champ) {
            if (in_array($champ->getAttribute('type'), ['checkbox', 'radio'], true) && ! $champ->hasAttribute('checked')) {
                continue;
            }
            $valeur = match (strtolower($champ->tagName)) {
                'select' => ($champ->querySelector('option[selected]') ?? $champ->querySelector('option'))->getAttribute('value'),
                'textarea' => preg_replace('/\r\n|\r|\n/', "\r\n", $champ->textContent),
                default => $champ->getAttribute('value') ?? '',
            };
            $paires[] = urlencode($champ->getAttribute('name')).'='.urlencode($valeur);
        }
        parse_str(implode('&', $paires), $saisie);

        return $saisie;
    };
});

test('renvoyer un formulaire tel qu’il s’affiche ne change rien', function (string $rubrique, bool $ecole, string $message) {
    $saisie = ($this->saisie)(($this->ouvrir)($rubrique, $ecole));
    $avant = [$this->site->fresh()->toArray(), $this->site->institution->fresh()->toArray()];

    ($this->envoyer)($rubrique, $saisie, $ecole)->assertRedirect();

    ($this->ouvrir)($rubrique, $ecole)->assertSeeText($message);
    expect(CampusSectionProposal::count())->toBe(0)
        ->and([$this->site->fresh()->toArray(), $this->site->institution->fresh()->toArray()])->toBe($avant);
})->with([
    'identité' => ['identite', true, 'Ces renseignements figurent déjà sur la page.'],
    'localisation' => ['localisation', true, 'Ces renseignements figurent déjà sur la page.'],
    'cycles et langues' => ['enseignement', true, 'Ces renseignements figurent déjà sur la page.'],
    'cycles, langues et horaires, par NTanova' => ['enseignement', false, 'Ces renseignements figurent déjà sur la page.'],
    'équipements' => ['equipements', true, 'Rien n’a changé : il manque un état pour au moins un équipement.'],
    'places et effectifs' => ['places_effectifs', true, 'Ces renseignements figurent déjà sur la page.'],
]);

test('renvoyer les horaires affichés ne crée aucune demande', function () {
    ($this->entrer)()->post(route('horaires.fiche', [$this->mandat, $this->site]), [
        'horaires' => ['matin', 'soir'], 'version' => $this->site->page_version, 'envoi' => (string) Str::uuid(), 'geste' => 'envoyer',
    ])->assertSessionHasErrors(['horaires' => 'Ces horaires figurent déjà sur la page.']);
    $this->post(route('horaires.fiche', [$this->mandat, $this->site]), ['version' => $this->site->page_version, 'envoi' => (string) Str::uuid(), 'geste' => 'apercu'])
        ->assertSessionHasErrors(['horaires' => 'Choisissez au moins un horaire.']);

    expect(PageProposal::count())->toBe(0);
});

test('« Ne pas modifier » garde un équipement, « Ne plus afficher » le retire', function () {
    [$eau, $informatique, , $cloture] = $this->site->facts;
    $page = ($this->ouvrir)('equipements');
    $saisie = ($this->saisie)($page);
    expect(collect($saisie['equipements'])->pluck('value')->unique()->all())->toBe(['']);

    $saisie['equipements']['bibliotheque']['value'] = 'present';
    ($this->envoyer)('equipements', $saisie)->assertSessionHasNoErrors();
    $demande = CampusSectionProposal::sole();
    ($this->ouvrir)('equipements', false)->assertSeeTextInOrder(['Pas encore affiché.', 'Proposé', 'Bibliothèque', 'Présent', 'Date affichée']);
    $this->get(route('admin.rubriques.apercu-famille', [$this->site, 'proposition' => $demande->id]))->assertOk()->assertSeeText(['Bibliothèque', 'Eau', 'Piscine']);
    ($this->publier)();
    expect(array_slice($this->site->facts, 0, 4))->toEqual([$eau, $informatique, ...array_slice($this->site->facts, 2, 1), $cloture])
        ->and(array_column($this->site->facts, 'label'))->toBe(['Eau', 'Salle informatique', 'Piscine', 'Clôture', 'Bibliothèque']);

    $page = ($this->ouvrir)('equipements');
    $saisie = ($this->saisie)($page);
    $piscine = collect(($this->formulaire)($page)->querySelectorAll('label'))->first(fn (Element $libelle): bool => str_starts_with(trim($libelle->textContent), 'Piscine'));
    parse_str(($this->formulaire)($page)->querySelector('#'.$piscine->getAttribute('for'))->getAttribute('name').'=retirer', $choix);
    $saisie = array_replace_recursive($saisie, $choix, ['equipements' => ['eau' => ['value' => 'retirer'], 'informatique' => ['note' => 'Dix postes']]]);
    ($this->envoyer)('equipements', $saisie)->assertSessionHasNoErrors();
    ($this->ouvrir)('equipements', false)->assertSeeTextInOrder(['Salle informatique', 'Six postes', 'Dix postes', 'Eau', 'Ne figurera plus sur la page', 'Piscine', 'Ne figurera plus sur la page'])
        ->assertDontSeeText('Cette demande ne change rien');
    ($this->publier)();
    expect(array_column($this->site->facts, 'note', 'label'))->toBe(['Salle informatique' => 'Dix postes', 'Clôture' => null, 'Bibliothèque' => null])
        ->and($this->site->facts[1])->toEqual($cloture);
});

test('places et effectifs : chaque ligne affichée se garde, se corrige, se retire, et on en ajoute', function () {
    [$cm1, $cm2] = $this->site->openings;
    $effectifs = $this->site->class_sizes;
    $saisie = ($this->saisie)(($this->ouvrir)('places_effectifs'));
    expect(array_column($saisie['openings'], 'level_label'))->toBe(['CM1', 'CM2', '6e'])->and($saisie['class_sizes'])->toHaveCount(1);

    $saisie['openings'][1]['state'] = 'complet';
    $saisie['openings'][2]['retirer'] = '1';
    ($this->envoyer)('places_effectifs', $saisie + ['ajouter' => 'openings'])->assertRedirect();
    $page = ($this->ouvrir)('places_effectifs');
    expect(CampusSectionProposal::count())->toBe(0)
        ->and(Arr::except(($this->saisie)($page), 'openings.3'))->toEqual($saisie)
        ->and(($this->saisie)($page)['openings'])->toHaveCount(4);

    $saisie['openings'][3] = ['cycle' => 'college', 'level_label' => '5e', 'state' => 'peu', 'detail' => '', 'expires_on' => ''];
    ($this->envoyer)('places_effectifs', $saisie)->assertSessionHasErrors(['openings.3.expires_on' => 'Il manque la date jusqu’à laquelle cette annonce est valable.']);
    expect(($this->saisie)(($this->ouvrir)('places_effectifs')))->toEqual($saisie);

    $saisie['openings'][3]['expires_on'] = '2027-06-30';
    ($this->envoyer)('places_effectifs', $saisie)->assertSessionHasNoErrors();
    ($this->publier)();
    expect($this->site->openings)->toEqual([$cm1, ['state' => 'complet', 'said_on' => $this->jour, 'source' => 'ecole'] + $cm2,
        ['cycle' => 'college', 'level_label' => '5e', 'state' => 'peu', 'detail' => null, 'said_on' => $this->jour, 'expires_on' => '2027-06-30', 'source' => 'ecole']])
        ->and($this->site->class_sizes)->toEqual($effectifs);
});

test('une première annonce est faite pour être lue : la décocher se dit avant de décider', function () {
    $this->site->forceFill(['openings' => [], 'show_openings_public' => false])->save();
    $saisie = ($this->saisie)(($this->ouvrir)('places_effectifs')->assertSeeText('Sans cette case, les familles ne voient pas ces lignes.'));
    // La case déjà cochée n'a rien à montrer tant qu'aucune ligne n'est écrite ; des lignes gardées de côté le restent.
    expect($saisie)->toHaveKey('show_openings_public')->not->toHaveKey('show_class_sizes_public');
    ($this->envoyer)('places_effectifs', $saisie)->assertSessionHasErrors(['rubrique' => 'Ces renseignements figurent déjà sur la page.']);

    $saisie['openings'][0] = ['cycle' => 'primaire', 'level_label' => 'CE2', 'state' => 'peu', 'detail' => '', 'expires_on' => '2027-06-30'];
    ($this->envoyer)('places_effectifs', Arr::except($saisie, 'show_openings_public'))->assertSessionHasNoErrors();
    $cachee = CampusSectionProposal::sole();
    ($this->ouvrir)('places_effectifs', false)->assertSeeText('Les familles ne verront pas les places, ni les effectifs : la case « Afficher » n’est pas cochée.');
    $cachee->delete();

    ($this->envoyer)('places_effectifs', $saisie)->assertSessionHasNoErrors();
    ($this->ouvrir)('places_effectifs', false)->assertSeeText('Les familles ne verront pas les effectifs : la case « Afficher » n’est pas cochée.');
    ($this->publier)();
    expect($this->site->show_openings_public)->toBeTrue()->and($this->site->openings)->toHaveCount(1);
    ($this->entrer)()->get(AdressesEcole::maPage($this->site, $this->mandat))->assertSeeText('Places et effectifs')->assertDontSeeText('Dire les places qui restent évite');

    ($this->envoyer)('places_effectifs', array_replace_recursive(($this->saisie)(($this->ouvrir)('places_effectifs')), ['openings' => [['retirer' => '1']]]))->assertSessionHasNoErrors();
    ($this->publier)();
    ($this->entrer)()->get(AdressesEcole::maPage($this->site, $this->mandat))->assertSeeText('Non affichés publiquement');
});

test('une année d’admission déjà affichée se modifie sans perdre ses pièces ni son calendrier', function () {
    $saisie = ['school_year' => '2026-2027', 'where_to_apply' => 'Au portail', 'declared_on' => $this->jour];
    ($this->envoyer)('admissions', $saisie)->assertRedirect();
    ($this->ouvrir)('admissions')->assertSeeText('2026-2027 figure déjà sur la page. Le lien « Modifier », à côté d’elle, permet de la corriger sans rien perdre.')
        ->assertSee('modifier=2026-2027', false);

    $saisie = ($this->saisie)(($this->ouvrir)('admissions', suite: ['modifier' => '2026-2027']));
    ($this->envoyer)('admissions', $saisie)->assertSessionHasErrors(['rubrique' => 'Ces renseignements figurent déjà sur la page.']);
    ($this->envoyer)('admissions', ['where_to_apply' => 'Au portail'] + $saisie)->assertSessionHasNoErrors();
    ($this->publier)();

    expect($this->site->admissions)->toHaveCount(1)
        ->and($this->site->admissions[0]['where_to_apply'])->toBe('Au portail')
        ->and($this->site->admissions[0]['documents'])->toBe(['Acte de naissance', 'Deux photos'])
        ->and(array_column($this->site->admissions[0]['steps'], 'starts_on', 'label'))->toBe(['' => '2026-08-01', 'Rentrée de janvier' => '2027-01-11']);
});

test('un envoi refusé garde tout ce qui a été écrit et s’ouvre sur le champ à corriger', function (string $rubrique, Closure $remplir, string $message, array $perdus = []) {
    $saisie = $remplir(($this->saisie)(($this->ouvrir)($rubrique)));

    ($this->envoyer)($rubrique, $saisie)->assertRedirect();
    $page = ($this->ouvrir)($rubrique);

    expect(($this->saisie)($page))->toEqual(Arr::except($saisie, $perdus))
        ->and(($this->formulaire)($page)->querySelector('[autofocus]')?->textContent)->toBe($message)
        ->and(CampusSectionProposal::count())->toBe(0);
})->with([
    'identité' => ['identite', fn (array $s): array => ['label' => 'Annexe', 'acronym' => 'LP', 'kind' => 'confessionnelle', 'facebook_public' => '0', 'website_url' => 'pas une adresse'] + $s,
        'Cette adresse web n’est pas valable : elle commence par https://.'],
    'localisation' => ['localisation', fn (array $s): array => ['landmark' => 'Portail bleu', 'latitude' => '-4.3', 'longitude' => ''] + $s,
        'La latitude et la longitude vont ensemble : il faut les deux, ou aucune.'],
    'cycles et langues' => ['enseignement', fn (array $s): array => ['teaching_languages' => ['fr', 'en'], 'curriculum_note' => 'Bilingue'] + Arr::except($s, 'cycles'),
        'Il faut au moins un cycle ou un niveau d’enseignement.'],
    'équipements' => ['equipements', fn (array $s): array => array_replace_recursive($s, ['equipements' => ['eau' => ['value' => 'retirer'], 'bibliotheque' => ['note' => 'Ouverte le midi']]]),
        'Il manque un état pour « Bibliothèque » : la précision seule ne suffit pas.'],
    'places et effectifs' => ['places_effectifs', fn (array $s): array => array_replace_recursive(Arr::except($s, 'show_openings_public'), ['openings' => [1 => ['retirer' => '1'], 2 => ['state' => 'peu', 'expires_on' => '2026-11-30']]]),
        'Cette date est passée : il faut aujourd’hui ou un jour à venir.'],
    'mot de la direction' => ['mot_direction', fn (array $s): array => ['statement_body' => "Bienvenue.\r\nLa cour est ouverte.", 'statement_stated_on' => '2100-01-01'] + $s,
        'La date de déclaration ne peut pas être dans le futur.'],
    'photos et logo' => ['photos', fn (array $s): array => ['kind' => 'gallery', 'subject' => 'cour', 'caption' => 'La cour', 'alt_text' => 'Cour ombragée', 'source' => 'Secrétariat', 'controle_personnes' => '1'] + $s,
        // Le navigateur ne rend jamais un fichier : la photo se choisit et se confirme de nouveau.
        'Il faut une image JPEG, PNG ou WebP.', ['controle_personnes']],
    'admissions' => ['admissions', fn (array $s): array => array_replace_recursive($s, ['school_year' => '2027-2028', 'where_to_apply' => 'Secrétariat', 'on_site_only' => '1', 'documents_text' => "Acte\r\nPhotos",
        'etapes' => ['dossiers' => ['starts_on' => '2027-09-15', 'ends_on' => '2027-08-01']]]), 'La date de fin de « Dépôt des dossiers » ne peut pas précéder le début.'],
    'références administratives' => ['agrements', fn (array $s): array => ['kind' => 'autre', 'reference' => 'Nº 44', 'issued_on' => '2025-05-12', 'source_label' => 'Ministère', 'source_url' => 'https://exemple.test/44'] + $s,
        'Il manque la précision : de quelle référence s’agit-il ?'],
    'actualités' => ['actualites', fn (array $s): array => ['kind' => 'rentree', 'title' => 'Portes ouvertes', 'body' => "Samedi.\r\nÀ 9 h.", 'published_on' => '2100-01-01', 'accord' => '1'] + $s,
        'La date de publication ne peut pas être dans le futur.'],
]);

test('chaque champ à remplir est marqué, pour l’école comme pour NTanova', function (bool $ecole) {
    foreach (array_keys(CampusSectionProposal::RUBRIQUES) as $rubrique) {
        $formulaire = ($this->formulaire)(($this->ouvrir)($rubrique, $ecole));
        foreach ($formulaire->querySelectorAll('[required]') as $champ) {
            $libelle = $champ->closest('label') ?? $formulaire->querySelector('label[for="'.$champ->getAttribute('id').'"]');
            $texte = (string) $libelle?->textContent;
            expect(str_contains($texte, '*') || str_contains($texte, '(obligatoire'))->toBeTrue(
                "Champ requis sans repère visible ({$rubrique}) : {$texte}"
            );
        }
    }
})->with(['l’école' => [true], 'NTanova' => [false]]);
