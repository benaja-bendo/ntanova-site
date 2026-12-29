<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create([
        'public_slug' => 'ecole-unifiee',
        'public_number' => 620001,
        'label' => 'Site Centre',
        'city' => 'Pointe-Noire',
        'public_phone' => '242061112233',
        'public_phone_agreed_on' => '2026-12-01',
    ]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->jour = ContenuRubrique::jour();
});

test('Ma page rassemble les 12 rubriques et offre l’aperçu famille depuis l’espace école et le mode assisté', function () {
    $this->actingAs($this->mandat->user);
    $this->get(route('ecole.espace', $this->mandat))
        ->assertRedirect(route('ecole.page.espace', $this->site->public_number));
    $this->get(route('ecole.page.espace', $this->site->public_number))
        ->assertOk()
        ->assertSee(route('ecole.page.hub', $this->site->public_number));

    $this->get(route('ecole.ma-page', [$this->mandat, $this->site]))
        ->assertRedirect(route('ecole.page.hub', $this->site->public_number));

    $this->get(route('ecole.page.hub', $this->site->public_number))
        ->assertOk()
        ->assertSeeText('Identité et liens')
        ->assertSeeText('Localisation et repère')
        ->assertSeeText('Cycles, langues et horaires')
        ->assertSeeText('Équipements sur place')
        ->assertSeeText('Places et effectifs')
        ->assertSeeText('Mot de la direction')
        ->assertSeeText('Aperçu famille');

    $this->get(route('ecole.page.apercu', $this->site->public_number))
        ->assertOk()
        ->assertSeeText('Aperçu famille')
        ->assertSeeText($this->site->institution->name);

    $relecteur = agentInterne('relecteur');
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))
        ->get(route('admin.rubriques.ma-page', $this->site))
        ->assertOk()
        ->assertSeeText('Corriger la page · '.$this->site->institution->name)->assertDontSeeText('sans mandat')
        // Ce compte ne peut pas ouvrir le dossier : aucun lien ne l'y mène.
        ->assertDontSee(route('admin.catalogue.site', $this->site), false);
});

test('dans l’aperçu famille, une formation s’ouvre dans l’aperçu et la carte sur le site public', function () {
    $this->site->forceFill(['latitude' => -4.79, 'longitude' => 11.86, 'position_source' => 'carte_en_ligne'])->save();
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->for($this->site)->create(['title' => 'Anglais', 'public_code' => 'anglais']);
    $adresse = route('ecole.page.apercu', $this->site->public_number);
    $page = $this->actingAs($this->mandat->user)->get($adresse)->assertOk()
        ->assertSee('href="'.route('annuaire').'/?vue=carte&amp;ecole=620001"', false)
        ->assertSee('href="'.$adresse.'?formation=anglais"', false);

    // Un chemin seul mènerait à une page absente de l'hôte des écoles.
    expect($page->getContent())->not->toMatch('~<main.*href="/ecoles/.*</main>~s');
    $this->get($adresse.'?formation=anglais')->assertOk()->assertSeeTextInOrder(['Votre sélection sur ce site', 'Anglais']);
});

test('identité : un gestionnaire peut changer le libellé du site mais pas le nom commun de l’établissement', function () {
    $gestionnaire = SchoolMembership::factory()->gestionnaire($this->site)->create();
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');

    $this->actingAs($gestionnaire->user);
    $this->post(route('ecole.rubriques.enregistrer', [$gestionnaire, $this->site, 'identite']), [
        'label' => 'Annexe Sud',
        'name' => 'Nouveau Nom Interdit',
    ])->assertForbidden();

    $this->post(route('ecole.rubriques.enregistrer', [$gestionnaire, $this->site, 'identite']), [
        'label' => 'Annexe Sud',
    ])->assertRedirect();

    $item = CampusSectionProposal::sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();

    expect($this->site->refresh()->label)->toBe('Annexe Sud');

    // Le directeur peut modifier le nom commun et le site web
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'identite']), [
            'label' => 'Annexe Sud',
            'name' => 'Groupe Scolaire Les Flamboyants',
            'acronym' => 'GSLF',
            'kind' => 'privee',
            'founded_year' => 2012,
            'website_url' => 'https://flamboyants.cg',
        ])->assertRedirect();
    $item2 = CampusSectionProposal::query()->whereKeyNot($item->id)->sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item2]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item2]), ['revision' => 2])->assertRedirect();

    $ecole = $this->site->institution->refresh();
    expect($ecole->name)->toBe('Groupe Scolaire Les Flamboyants')
        ->and($ecole->acronym)->toBe('GSLF')
        ->and($ecole->website_url)->toBe('https://flamboyants.cg');
});

test('localisation, enseignement, équipements, places/effectifs et mot de la direction suivent le cycle complet', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $publierDerniere = function () use ($decideur, $publier): void {
        $item = CampusSectionProposal::query()->where('status', 'envoyee')->sole();
        $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
            ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
        $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
            ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();
    };

    // 1. Localisation
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'localisation']), [
            'city' => 'Pointe-Noire', 'district' => 'Tié-Tié', 'neighbourhood' => 'Mbota',
            'landmark' => 'En face du marché central', 'latitude' => '-4.7781', 'longitude' => '11.8636',
        ])->assertRedirect();
    $publierDerniere();
    $this->site->refresh();
    expect($this->site->district)->toBe('Tié-Tié')
        ->and($this->site->landmark)->toBe('En face du marché central')
        ->and($this->site->position_source)->toBe('ecole');

    // 2. Enseignement (ajout college, langues ; horaires ignorés, ils ont leur propre chemin ; refus retrait cycle utilisé par une formation)
    CampusProgram::factory()->for($this->site)->create(['cycle' => 'primaire', 'title' => 'Classe CM2']);
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'enseignement']), [
            'cycles' => ['college'], 'declared_on' => $this->jour,
        ])->assertSessionHasErrors('cycles');

    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'enseignement']), [
        'cycles' => ['primaire', 'college'],
        'teaching_languages' => ['fr', 'en'],
        'shifts' => ['matin', 'apres_midi'],
        'curriculum_note' => 'Programme officiel bilingue',
        'declared_on' => $this->jour,
    ])->assertRedirect();
    $publierDerniere();
    expect($this->site->cycles()->actifs()->pluck('cycle')->sort()->values()->all())->toBe(['college', 'primaire'])
        ->and($this->site->refresh()->curriculum_note)->toBe('Programme officiel bilingue')
        ->and($this->site->shifts)->toBe(['matin', 'apres_midi']);

    // 3. Équipements
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'equipements']), [
            'observed_on' => $this->jour,
            'equipements' => [
                'bibliotheque' => ['value' => 'present', 'note' => 'Ouverte midi'],
                'cantine' => ['value' => 'absent', 'note' => ''],
            ],
        ])->assertRedirect();
    $publierDerniere();
    expect(collect($this->site->refresh()->facts)->pluck('key')->all())->toContain('bibliotheque', 'cantine');

    // 4. Places et effectifs
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'places_effectifs']), [
            'show_openings_public' => '1',
            'show_class_sizes_public' => '1',
            'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'said_on' => $this->jour, 'expires_on' => '2027-02-01']],
            'class_sizes' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'band' => '20_a_34', 'said_on' => $this->jour]],
        ])->assertRedirect();
    $publierDerniere();
    expect($this->site->refresh()->show_openings_public)->toBeTrue()
        ->and($this->site->openings)->toHaveCount(1)
        ->and($this->site->class_sizes)->toHaveCount(1);

    // 5. Mot de la direction puis retrait
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'mot_direction']), [
            'statement_body' => 'Bienvenue dans notre établissement.',
            'statement_stated_on' => $this->jour,
        ])->assertRedirect();
    $publierDerniere();
    expect($this->site->refresh()->statement_body)->toBe('Bienvenue dans notre établissement.');

    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.retirer', [$this->mandat, $this->site, 'mot_direction']), ['cible' => 'mot'])
        ->assertRedirect();
    $publierDerniere();
    expect($this->site->refresh()->statement_body)->toBeNull();
});

test('retrait urgent passe en tête de file et retire le numéro public ou la photo', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $media = CampusMedia::factory()->for($this->site)->create(['kind' => 'cover', 'caption' => 'Cour']);
    $accordTel = PublicationAgreement::factory()->for($this->site)->create([
        'membership_id' => $this->mandat->id,
        'author_id' => $this->mandat->user_id,
        'section' => RubriquePublique::Telephone,
        'status' => 'constate',
        'verified_by' => $decideur->id,
        'verified_at' => now(),
        'published_by' => $publier->id,
        'published_at' => now(),
        'observed_at' => now(),
        'payload' => ['numero' => '242061112233'],
    ]);

    // Proposition normale d'abord
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'mot_direction']), [
            'statement_body' => 'Texte ordinaire', 'statement_stated_on' => $this->jour,
        ])->assertRedirect();

    // Retrait urgent du numéro public ensuite
    $this->post(route('ecole.ma-page.retrait-urgent', [$this->mandat, $this->site]), [
        'rubrique' => 'telephone',
        'cible' => '242061112233',
        'motif' => 'Ancien numéro réattribué à un particulier',
    ])->assertRedirect(route('ecole.page.hub', $this->site->public_number));

    $urgent = CampusSectionProposal::query()->where('urgent', true)->sole();
    expect($urgent->section)->toBe('telephone')->and($urgent->urgent_reason)->toContain('particulier');

    // En admin, le retrait urgent apparaît en tête de file avec le nom de l'école et du site
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));
    $html = $this->get(route('admin.rubriques.index'))->assertOk()
        ->assertSeeText($this->site->institution->name)
        ->assertSeeText($this->site->label)
        ->getContent();
    expect(strpos($html, 'Prioritaire · Retrait urgent'))->toBeLessThan(strpos($html, 'Texte ordinaire'));

    // Masquage immédiat en public dès le dépôt du retrait urgent (avant même approbation)
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('06 111 22 33');

    // Depuis la file globale (retour=index), l'approbation ramène directement sur la file admin
    $this->post(route('admin.rubriques.agir', [$this->site, $urgent]), ['geste' => 'approuver', 'revision' => 1, 'retour' => 'index'])
        ->assertRedirect(route('admin.rubriques.index'));
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $urgent]), ['revision' => 2])->assertRedirect();

    expect($this->site->refresh()->public_phone)->toBeNull()
        ->and($accordTel->refresh()->status)->toBe('retire');

    // Retrait urgent photo : immédiatement masquée en public (404), puis réaffichée si refusé ou retirée si publié
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.ma-page.retrait-urgent', [$this->mandat, $this->site]), [
            'rubrique' => 'photos', 'cible' => $media->id, 'motif' => 'Enfant reconnaissable',
        ])->assertRedirect();
    $urgentPhoto = CampusSectionProposal::query()->where('section', 'photos')->where('urgent', true)->sole();
    $this->get(route('annuaire.media', [$this->site->public_number, $media->public_code, 'apercu']))->assertNotFound();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Cour');

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $urgentPhoto]), ['geste' => 'approuver', 'revision' => 1, 'retour' => 'index'])
        ->assertRedirect(route('admin.rubriques.index'));
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $urgentPhoto]), ['revision' => 2])->assertRedirect();

    expect($media->refresh()->retired_at)->not->toBeNull();

    // Mot de la direction sans date est strictement refusé avec un libellé français (pas "statement stated on")
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'mot_direction']), [
            'statement_body' => 'Sans date',
        ])->assertSessionHasErrors([
            'statement_stated_on' => 'Le champ « Date de déclaration » est obligatoire.',
        ]);

    // Même quand un mot est déjà publié, la date du formulaire reste vide et le rappel est au format français
    $this->site->forceFill(['statement_body' => 'Ancien mot', 'statement_stated_on' => '2026-12-10'])->save();
    $this->get(route('ecole.rubriques.site', [$this->mandat, $this->site, 'mot_direction']))
        ->assertRedirect(route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']));
    $this->get(route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']))
        ->assertOk()
        ->assertSee('name="statement_stated_on" value=""', false)
        ->assertSeeText('10 décembre 2026')
        ->assertDontSeeText('2026-12-10');
});
