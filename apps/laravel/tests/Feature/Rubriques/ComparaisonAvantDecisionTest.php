<?php

use App\Actions\Rubriques\ComparerRubrique;
use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ElementRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Illuminate\Support\Facades\Storage;

/** Tout ce qu'une publication changera se lit avant la décision, avec des mots, et rien d'autre. */
beforeEach(function () {
    Storage::fake('local');
    $this->jour = ContenuRubrique::jour();
    $this->site = Campus::factory()->publiee()->enRelecture()->create([
        'public_slug' => 'palmiers', 'public_number' => 610070, 'label' => 'Centre', 'city' => 'Brazzaville', 'district' => 'Moungali',
        'landmark' => 'Derrière le marché', 'latitude' => -4.262, 'longitude' => 15.262, 'position_source' => 'carte_en_ligne',
        'signboard_phone' => '242060000009',
    ]);
    $this->site->institution->update(['name' => 'Les Palmiers']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'college']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();

    $this->proposer = fn (string $section, array $champs, mixed $fichier = null): CampusSectionProposal => app(ProposerRubrique::class)
        ->enregistrer($this->mandat->user, $this->site->id, $section, $this->mandat->id, $champs, $fichier);
    $this->retirer = fn (string $section, string $cible): CampusSectionProposal => app(ProposerRubrique::class)
        ->retirer($this->mandat->user, $this->site->id, $section, $cible, $this->mandat->id);
    $this->page = function (CampusSectionProposal $item, bool $ecole = false): HTMLDocument {
        $this->flushSession();
        $ecole ? $this->actingAs($this->mandat->user) : $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
        $adresse = match (true) {
            $ecole => route('ecole.page.rubrique', [$this->site->public_number, CampusSectionProposal::slugPour($item->section)]),
            $item->section === 'telephone' => route('admin.rubriques.index'),
            default => route('admin.rubriques.site', [$this->site, $item->section]),
        };

        return HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR);
    };
    // La carte d'une demande ouverte : celle qui porte ses boutons.
    $this->carte = fn (CampusSectionProposal $item, bool $ecole = false): HTMLElement => ($this->page)($item, $ecole)->querySelector('form[action*="/suivi/'.$item->id.'"]')->closest('article');
    $this->lire = fn (CampusSectionProposal $item, bool $ecole = false): string => preg_replace('/\s+/u', ' ', ($this->carte)($item, $ecole)->textContent);
});

dataset('rubriques', function () {
    $jour = fn (): string => ContenuRubrique::jour();
    $long = implode("\n", array_map(fn (int $n): string => 'Ligne '.$n.' du mot, avec ce que l’école tient à dire aux familles.', range(1, 8)));

    return [
        'identité' => ['identite', [], ['label' => 'Annexe du marché', 'acronym' => 'LP'], ['label' => 'Annexe du marché', 'acronym' => 'PL'],
            ['Nom du lieu', 'Centre', 'Annexe du marché', 'Sigle', 'LP']],
        'repère' => ['localisation', [], ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail bleu, face à la pharmacie', 'latitude' => '-4.262', 'longitude' => '15.262'],
            ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail vert, face à la pharmacie', 'latitude' => '-4.262', 'longitude' => '15.262'],
            ['Repère', 'Derrière le marché', 'Portail bleu, face à la pharmacie']],
        'position' => ['localisation', [], ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Derrière le marché', 'latitude' => '-4.3', 'longitude' => '15.262'],
            ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Derrière le marché'],
            ['-4.262, 15.262', '-4.3, 15.262', 'Position prise sur une carte en ligne', 'Position donnée par l’établissement']],
        'enseignement' => ['enseignement', ['teaching_languages' => ['fr'], 'languages_source' => 'administration', 'languages_declared_on' => '2026-01-05'],
            fn () => ['cycles' => ['college', 'lycee'], 'teaching_languages' => ['fr', 'en'], 'curriculum_note' => 'Séries A et D', 'declared_on' => $jour()],
            fn () => ['cycles' => ['college', 'lycee'], 'teaching_languages' => ['fr', 'es'], 'curriculum_note' => 'Séries A et D', 'declared_on' => $jour()],
            ['Collège, Lycée', 'Français, Anglais', 'Séries A et D', '5 janvier 2026, d’après NTanova', 'd’après l’établissement']],
        'équipements' => ['equipements', ['facts' => [
            ['key' => 'cantine', 'value' => 'oui', 'source' => 'ecole', 'observed_on' => '2026-01-05', 'note' => 'Le midi'],
            ['key' => 'eau', 'value' => 'present', 'source' => 'terrain', 'observed_on' => '2026-01-05', 'note' => null],
        ]],
            fn () => ['observed_on' => $jour(), 'equipements' => ['eau' => ['value' => 'absent'], 'informatique' => ['value' => 'present', 'note' => 'Six postes'], 'cantine' => ['value' => 'retirer']]],
            fn () => ['observed_on' => $jour(), 'equipements' => ['eau' => ['value' => 'absent'], 'informatique' => ['value' => 'present', 'note' => 'Dix postes'], 'cantine' => ['value' => 'retirer']]],
            ['Salle informatique', 'Six postes', 'Eau', 'Absent', 'Cantine', 'Présent · Le midi', 'Ne figurera plus sur la page', 'vu sur place']],
        'places' => ['places_effectifs', ['show_openings_public' => true, 'openings' => [['cycle' => 'college', 'level_label' => '5e', 'state' => 'peu', 'said_on' => '2026-01-05', 'expires_on' => '2027-01-05']]],
            ['show_openings_public' => 1, 'openings' => [['cycle' => 'college', 'level_label' => '6e', 'state' => 'complet', 'detail' => 'Liste d’attente', 'expires_on' => '2027-06-30']], 'class_sizes' => [['cycle' => 'college', 'level_label' => '6e', 'band' => '35_a_49']]],
            ['show_openings_public' => 1, 'openings' => [['cycle' => 'college', 'level_label' => '4e', 'state' => 'complet', 'detail' => 'Liste d’attente', 'expires_on' => '2027-06-30']], 'class_sizes' => [['cycle' => 'college', 'level_label' => '6e', 'band' => '35_a_49']]],
            ['Collège · 5e', 'Peu de places', 'Collège · 6e', 'Complet', 'Liste d’attente', '30 juin 2027', '35 à 49 élèves', 'non affiché']],
        'mot' => ['mot_direction', ['statement_body' => 'Ancien mot de la direction.', 'statement_stated_on' => '2026-01-05'],
            fn () => ['statement_body' => $long."\nUn essai est possible.", 'statement_stated_on' => $jour()],
            fn () => ['statement_body' => $long."\nAucun essai n’est possible.", 'statement_stated_on' => $jour()],
            ['Ancien mot de la direction.', 'Ligne 1 du mot', 'Ligne 8 du mot', 'Un essai est possible.', '5 janvier 2026']],
        'admissions' => ['admissions', ['admissions' => [['school_year' => '2026-2027', 'declared_on' => '2026-01-05', 'where_to_apply' => 'Au portail', 'documents' => ['Une photo'], 'steps' => []]]],
            fn () => ['target_key' => '2026-2027', 'school_year' => '2026-2027', 'declared_on' => $jour(), 'where_to_apply' => 'Au secrétariat', 'on_site_only' => 1, 'documents_text' => "Acte de naissance\nDeux photos", 'etapes' => ['dossiers' => ['starts_on' => '2026-08-01', 'ends_on' => '2026-09-15']]],
            fn () => ['target_key' => '2026-2027', 'school_year' => '2026-2027', 'declared_on' => $jour(), 'where_to_apply' => 'Au secrétariat', 'on_site_only' => 1, 'documents_text' => "Acte de naissance\nDeux photos", 'etapes' => ['dossiers' => ['starts_on' => '2026-08-01', 'ends_on' => '2026-09-20']]],
            ['Au portail', 'Au secrétariat', 'Dépôt sur place uniquement', 'Une photo', 'Acte de naissance', 'Deux photos', 'Dépôt des dossiers', '1er août 2026', '15 septembre 2026']],
        'références' => ['agrements', [],
            ['kind' => 'autre', 'custom_kind' => 'Récépissé', 'reference' => 'Nº 44', 'evidence' => 'document_vu', 'issued_on' => '2025-05-12', 'source_label' => 'Ministère', 'source_url' => 'https://exemple.test/44'],
            ['kind' => 'autre', 'custom_kind' => 'Récépissé', 'reference' => 'Nº 44', 'evidence' => 'document_vu', 'issued_on' => '2025-05-12', 'source_label' => 'Ministère', 'source_url' => 'https://exemple.test/45'],
            ['Récépissé', 'Nº 44', 'Tout l’établissement', '12 mai 2025', 'Ministère', 'https://exemple.test/44', 'Cité par l’école (document pas encore vu)']],
        'actualités' => ['actualites', [],
            fn () => ['kind' => 'rentree', 'title' => 'Portes ouvertes', 'body' => 'Visite samedi à 9 h.', 'published_on' => $jour(), 'accord' => 1],
            fn () => ['kind' => 'rentree', 'title' => 'Portes ouvertes', 'body' => 'Visite samedi à 10 h.', 'published_on' => $jour(), 'accord' => 1],
            ['Rentrée', 'Portes ouvertes', 'Visite samedi à 9 h.', 'Établissement']],
    ];
});

test('chaque rubrique s’écrit en entier avant « Accepter », et deux demandes ne se lisent jamais pareil', function (string $section, array $enLigne, array $a, array $b, array $mots) {
    $this->site->forceFill($enLigne)->save();
    [$premiere, $seconde] = [($this->proposer)($section, $a), ($this->proposer)($section, $b)];

    $texte = ($this->lire)($premiere);
    expect($texte)->toContain('Aujourd’hui sur la page', 'Proposé', 'Accepter', ...$mots)
        ->not->toMatch('/carte_en_ligne|\.\.\.|…|élément\(s\)|non_precise|college|35_a_49/')
        ->and($texte)->not->toBe(($this->lire)($seconde));
})->with('rubriques');

test('une demande d’un seul champ montre un seul champ', function () {
    $lieu = ($this->proposer)('localisation', ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail bleu', 'latitude' => '-4.262', 'longitude' => '15.262']);
    expect(($this->lire)($lieu))->toContain('Repère')->not->toMatch('/Ville|Arrondissement|Quartier|Position|Commun/');

    // Le formulaire renvoie tous les équipements : seul celui qui change s'affiche, avec la date.
    $eau = ['key' => 'eau', 'value' => 'present', 'source' => 'ecole', 'observed_on' => '2026-01-05', 'note' => null];
    $this->site->forceFill(['facts' => [$eau, ['key' => 'cloture'] + $eau]])->save();
    $equipements = ($this->proposer)('equipements', ['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'present'], 'cloture' => ['value' => 'absent']]]);
    expect(($this->lire)($equipements))->toContain('Clôture', '5 janvier 2026')->not->toContain('Eau');
    $date = ($this->proposer)('equipements', ['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'present'], 'cloture' => ['value' => 'present']]]);
    expect(($this->lire)($date))->toContain('Seule la date change.', '5 janvier 2026')->not->toMatch('/Proposé(?!e)/u');
});

test('un retrait dit ce qui disparaîtra', function () {
    $formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Couture', 'cycle' => 'college']);
    $acte = ['program_id' => $formation->id, 'kind' => 'agrement', 'reference' => 'Arrêté 12', 'source_label' => 'Ministère', 'evidence' => 'dit_ecole'];
    $article = ['kind' => 'evenement', 'title' => 'Kermesse', 'body' => 'Dimanche dans la cour.', 'published_on' => '2026-01-05'];
    $this->site->forceFill(['statement_body' => 'Bienvenue à tous.', 'statement_stated_on' => '2026-01-05', 'accreditations' => [$acte], 'posts' => [$article],
        'admissions' => [['school_year' => '2026-2027', 'declared_on' => '2026-01-05', 'where_to_apply' => 'Au portail']], 'landmark' => 'Appelez le 06 000 00 09'])->save();

    foreach ([
        ['mot_direction', 'mot', ['Bienvenue à tous.']],
        ['admissions', '2026-2027', ['2026-2027', 'Au portail']],
        ['agrements', ContenuRubrique::cleAgrement($acte), ['Arrêté 12', 'Couture', 'Ministère']],
        ['actualites', ContenuRubrique::cleActualite($article), ['Kermesse', 'Dimanche dans la cour.']],
    ] as [$section, $cible, $mots]) {
        expect(($this->lire)(($this->retirer)($section, $cible)))->toContain('Ne figurera plus sur la page', ...$mots)->not->toMatch('/Proposé(?!e)/u');
    }

    $numero = app(ProposerRubrique::class)->retirerEnUrgence($this->mandat->user, $this->site->id, 'telephone', '060000009', 'Numéro erroné', $this->mandat->id);
    expect(($this->lire)($numero))->toContain('Ne figurera plus sur la page', '+242060000009', 'Numéro de l’enseigne', 'Déjà masqué', 'Ce numéro reste écrit dans : Repère.');
});

test('une photo se juge en image, avec sa légende et son texte de remplacement', function () {
    $publier = function (CampusSectionProposal $item): void {
        foreach (['agir' => ['geste' => 'approuver', 'revision' => 1], 'publier' => ['revision' => 2]] as $route => $champs) {
            $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent))
                ->post(route('admin.rubriques.'.$route, [$this->site, $item]), $champs)->assertSessionHasNoErrors()->assertRedirect();
        }
    };
    $photo = fn (string $legende, string $alt): CampusSectionProposal => ($this->proposer)('photos',
        ['kind' => 'cover', 'subject' => 'cour', 'caption' => $legende, 'alt_text' => $alt, 'source' => 'Téléphone privé', 'controle_personnes' => 1], creerImageTest());
    $images = fn (CampusSectionProposal $item, bool $ecole = false): array => array_map(fn (HTMLElement $i): string => $i->getAttribute('src'),
        iterator_to_array(($this->carte)($item, $ecole)->querySelectorAll('.comparaison img')));

    $premiere = $photo('Façade', 'Bâtiment vert');
    expect(($this->lire)($premiere))->toContain('Photo de couverture', 'Façade', 'Bâtiment vert', 'Cour', 'Pas encore affiché')->not->toContain('Téléphone privé')
        ->and($images($premiere))->toHaveCount(1);
    $publier($premiere);

    $remplacement = $photo('Nouvelle cour', 'Cour pavée');
    expect(($this->lire)($remplacement))->toContain('Façade', 'Nouvelle cour', 'Bâtiment vert', 'Cour pavée')
        ->and($images($remplacement))->toHaveCount(2);
    foreach ($images($remplacement) as $adresse) {
        $this->get($adresse)->assertOk()->assertHeader('Content-Type', 'image/webp');
    }

    // Masquée sur la page pendant l'urgence, la photo reste visible pour la seule personne qui décide.
    $media = CampusMedia::query()->actifs()->sole();
    $urgence = app(ProposerRubrique::class)->retirerEnUrgence($this->mandat->user, $this->site->id, 'photos', $media->id, 'Un visage', $this->mandat->id);
    expect(($this->lire)($urgence))->toContain('Ne figurera plus sur la page', 'Façade', 'Bâtiment vert', 'Déjà masqué');
    [$adresse] = $images($urgence);
    $this->get($adresse)->assertOk();
    expect($images($urgence, true))->toBe([]);
    $this->get(route('ecole.page.rubrique.apercu', [$this->site->public_number, $urgence, 'image' => 'avant']))->assertNotFound();
    $publier($urgence);
    $this->get($adresse)->assertNotFound();
});

test('ouverte, une demande se compare à la page du moment ; décidée, à celle de l’envoi', function () {
    $mot = fn (string $texte): CampusSectionProposal => ($this->proposer)('mot_direction', ['statement_body' => $texte, 'statement_stated_on' => $this->jour]);
    $suivi = fn (CampusSectionProposal $item): string => preg_replace('/\s+/u', ' ', ($this->page)($item)->getElementById('demande-'.$item->id)->textContent);
    $this->site->forceFill(['statement_body' => 'Mot du début.', 'statement_stated_on' => $this->jour])->save();
    [$refusee, $ancienne] = [$mot('Mot refusé.'), $mot('Mot sans valeur gardée.')];
    $ancienne->forceFill(['status' => 'retiree', 'payload' => collect($ancienne->payload)->except(ElementRubrique::AVANT)->all()])->save();
    $this->site->forceFill(['statement_body' => 'Mot changé depuis.'])->save();

    expect(($this->lire)($refusee))->toContain('Mot changé depuis.', 'Mot refusé.')->not->toContain('Mot du début.');
    $this->post(route('admin.rubriques.agir', [$this->site, $refusee]), ['geste' => 'refuser', 'revision' => 1, 'message' => 'Déjà remplacé.'])->assertSessionHasNoErrors();
    expect($suivi($refusee))->toContain('Sur la page à l’envoi', 'Mot du début.', 'Mot refusé.')->not->toContain('Mot changé depuis.', 'Aujourd’hui sur la page')
        ->and($suivi($ancienne))->toContain('Mot sans valeur gardée.', 'n’a pas été gardé')->not->toContain('Mot du début.', 'Mot changé depuis.');
});

test('la preuve appartient à NTanova : l’école ne la choisit pas, ne la force pas et ne la lit pas', function () {
    $champs = ['kind' => 'agrement', 'reference' => 'Arrêté 12', 'source_label' => 'Ministère'];
    $this->actingAs($this->mandat->user)->get(route('ecole.page.rubrique', [$this->site->public_number, 'references-administratives']))->assertOk()
        ->assertSeeText('Référence exacte du document')->assertDontSeeText('Preuve')->assertDontSee('name="evidence"', false);
    // Requête forgée, et sans date : elle ne devient jamais un document vu.
    $this->post(route('ecole.page.rubrique.enregistrer', [$this->site->public_number, 'references-administratives']), $champs + ['evidence' => 'document_vu'])->assertSessionHasNoErrors();
    $acte = CampusSectionProposal::sole();
    expect($acte->payload['apres']['evidence'])->toBe('dit_ecole')->and($acte->evidence['mode'])->toBe('dit_ecole');

    $acte->forceFill(['evidence' => ['mode' => 'dit_ecole', 'provenance' => ['source_label' => 'Appel du voisin', 'motif' => 'Doute interne']]])->save();
    // Un constat de terrain que la page publique tait ne s'apprend pas ici.
    $this->site->forceFill(['facts' => [['key' => 'eau', 'value' => 'absent', 'source' => 'terrain', 'observed_on' => '2026-01-05', 'note' => 'Robinet à sec']]])->save();
    $equipements = ($this->proposer)('equipements', ['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'present']]]);

    expect(($this->lire)($acte))->toContain('Preuve', 'document pas encore vu')->not->toContain('Document vu')
        ->and(($this->lire)($acte, true))->toContain('Arrêté 12', 'Ministère')->not->toMatch('/Preuve|pas encore vu|Appel du voisin|Doute interne/')
        ->and(($this->lire)($equipements, true))->toContain('Présent')->not->toMatch('/Robinet|Absent|vu sur place/');

    // En interne, le choix reste entier et rien n'est coché d'avance.
    $choix = ($this->page)($acte)->querySelector('select[name="evidence"]');
    expect($choix->hasAttribute('required'))->toBeTrue()->and($choix->querySelector('option')->getAttribute('value'))->toBe('')
        ->and($choix->querySelectorAll('option')->length)->toBe(3)->and($choix->querySelectorAll('option[selected]')->length)->toBe(0);
    $envoi = route('admin.rubriques.enregistrer', [$this->site, 'agrements']);
    $this->post($envoi, $champs)->assertSessionHasErrors('evidence');
    $this->post($envoi, $champs + ['evidence' => 'document_vu'])->assertSessionHasErrors('issued_on');
});

test('deux demandes différentes se distinguent sur « Ma page » sans l’ouvrir', function () {
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'lycee']);
    $present = ['value' => 'present'];
    $place = fn (string $cycle): array => ['cycle' => $cycle, 'state' => 'complet', 'expires_on' => '2027-06-30'];
    $effectif = ['cycle' => 'college', 'band' => '35_a_49'];
    $this->site->forceFill(['openings' => [$place('college') + ['said_on' => '2026-01-05']]])->save();
    $attendus = [
        'Équipements : Eau (absent), Salle informatique' => ['equipements', ['observed_on' => $this->jour, 'equipements' => ['eau' => ['value' => 'absent'], 'informatique' => $present]]],
        'et 2 autres' => ['equipements', ['observed_on' => $this->jour, 'equipements' => array_fill_keys(['eau', 'informatique', 'terrain_sport', 'cloture', 'toilettes'], $present)]],
        'et 1 autre' => ['equipements', ['observed_on' => $this->jour, 'equipements' => array_fill_keys(['eau', 'informatique', 'terrain_sport', 'cloture'], $present)]],
        'Localisation : Brazzaville · Moungali · Portail bleu' => ['localisation', ['city' => 'Brazzaville', 'district' => 'Moungali', 'landmark' => 'Portail bleu']],
        'Places : Collège, Lycée · Effectifs : Collège' => ['places_effectifs', ['openings' => [$place('college'), $place('lycee'), $place('college')], 'class_sizes' => [$effectif]]],
        'Places et effectifs : plus rien d’annoncé' => ['places_effectifs', ['openings' => [$place('college') + ['retirer' => '1']]]],
    ];
    foreach ($attendus as [$section, $champs]) {
        ($this->proposer)($section, $champs);
    }

    $resumes = CampusSectionProposal::all()->map(fn (CampusSectionProposal $item): string => ContenuRubrique::resume($item));
    expect($resumes->unique())->toHaveCount(6)->and($resumes->implode(' | '))->not->toContain('(s)');
    $page = $this->actingAs($this->mandat->user)->get(route('ecole.page.hub', $this->site->public_number))->assertOk();
    foreach (array_keys($attendus) as $mots) {
        expect($resumes->implode(' | '))->toContain($mots);
    }
    // La page a déjà nommé la rubrique : elle ne la répète pas.
    foreach (['Équipements sur place · Eau (absent), Salle informatique', 'et 2 autres', 'et 1 autre', 'Localisation et repère · Brazzaville · Moungali · Portail bleu',
        'Places et effectifs · Places : Collège, Lycée · Effectifs : Collège', 'Places et effectifs · plus rien d’annoncé'] as $mots) {
        $page->assertSeeText($mots);
    }
});

test('une demande pas encore enregistrée se compare déjà, pour que l’école lise avant de confirmer', function () {
    $brouillon = (new CampusSectionProposal)->forceFill(['campus_id' => $this->site->id, 'section' => 'mot_direction', 'operation' => 'enregistrer', 'target_key' => 'mot',
        'membership_id' => $this->mandat->id, 'payload' => ['apres' => ['statement_body' => 'Bienvenue.', 'statement_stated_on' => $this->jour]]]);
    $this->site->forceFill(['statement_body' => 'Ancien mot.', 'statement_stated_on' => $this->jour])->save();

    expect(app(ComparerRubrique::class)->handle($brouillon, $this->site, $this->mandat))
        ->sens->toBe('changer')->dates->toBeNull()
        ->lignes->toBe([['champ' => 'Mot de la direction', 'avant' => 'Ancien mot.', 'apres' => 'Bienvenue.']]);
    $this->assertDatabaseCount('campus_section_proposals', 0);
});

test('un changement commun nomme les autres sites, et la page n’affiche aucun nom technique', function () {
    Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['public_slug' => 'annexe', 'public_number' => 610071, 'label' => 'Annexe', 'city' => 'Dolisie']);
    Campus::factory()->publiee()->enRelecture()->for($this->site->institution)->create(['public_slug' => 'nkayi', 'public_number' => 610072, 'label' => null, 'city' => 'Nkayi']);
    $direction = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $mot = app(ProposerRubrique::class)->enregistrer($direction->user, $this->site->id, 'mot_direction', $direction->id, ['statement_body' => 'Bienvenue.', 'statement_stated_on' => $this->jour]);
    expect(($this->lire)($mot))->toContain('Vaut aussi pour : Annexe (Dolisie) ; Nkayi.');

    $this->site->forceFill(['facts' => [['key' => 'eau', 'value' => 'present', 'source' => 'terrain', 'observed_on' => '2026-01-05']]])->save();
    foreach ([route('admin.rubriques.site', [$this->site, 'localisation']), route('admin.catalogue.site', $this->site)] as $adresse) {
        $this->get($adresse)->assertOk()->assertSeeText('Position prise sur une carte en ligne')->assertDontSeeText('(carte_en_ligne)');
    }
    $this->get(route('admin.rubriques.site', [$this->site, 'equipements']))->assertSeeText('Eau : Présent · vu sur place')->assertDontSeeText('(terrain)');
});
