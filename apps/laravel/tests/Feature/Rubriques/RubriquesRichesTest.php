<?php

use App\Actions\Pages\ChangerPublication;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'lycee-test', 'public_number' => 610002, 'label' => 'Campus Nord']);
    CampusCycle::factory()->for($this->site)->create();
    $this->formation = CampusProgram::factory()->for($this->site)->create(['title' => 'Informatique', 'public_code' => 'info']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->jour = ContenuRubrique::jour();
});

test('cycle complet admissions : proposition, modération, publication, mise à jour et retrait', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');

    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'admissions']), [
            'school_year' => '2026-2027',
            'where_to_apply' => 'Secrétariat du bâtiment A',
            'on_site_only' => '1',
            'documents_text' => "Acte de naissance\nDeux photos d'identité",
            'etapes' => [
                'dossiers' => ['starts_on' => '2026-08-01', 'ends_on' => '2026-09-15'],
                'rentree' => ['starts_on' => '2026-10-05', 'ends_on' => ''],
            ],
            'declared_on' => $this->jour,
        ])->assertRedirect();

    $item = CampusSectionProposal::sole();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Secrétariat du bâtiment A');

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();

    $this->get($this->site->adressePublique().'/')->assertOk()
        ->assertSeeText('2026-2027')
        ->assertSeeText('Secrétariat du bâtiment A')
        ->assertSeeText('Acte de naissance');

    // Retrait de l'admission
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.retirer', [$this->mandat, $this->site, 'admissions']), ['cible' => '2026-2027'])
        ->assertRedirect();
    $retrait = CampusSectionProposal::query()->where('operation', 'retirer')->sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $retrait]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $retrait]), ['revision' => 2])->assertRedirect();

    expect($this->site->refresh()->admissions)->toBe([]);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Secrétariat du bâtiment A');
});

test('admissions invalides refusées : dates inversées ou date future', function () {
    $this->actingAs($this->mandat->user);
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'admissions']), [
        'school_year' => '2026-2027',
        'declared_on' => $this->jour,
        'etapes' => ['dossiers' => ['starts_on' => '2026-09-15', 'ends_on' => '2026-08-01']],
    ])->assertSessionHasErrors('etapes.dossiers.ends_on');

    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'admissions']), [
        'school_year' => '2026-2027',
        'declared_on' => '2100-01-01',
    ])->assertSessionHasErrors('declared_on');
});

test('cycle complet agréments : ajout lié à une formation, validation, publication et retrait', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');

    $this->actingAs($this->mandat->user);
    // Lien non https refusé. La preuve et sa date ne regardent que NTanova : l'école n'est pas arrêtée dessus.
    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'agrements']), [
        'kind' => 'agrement', 'reference' => 'Arrêté 12', 'evidence' => 'document_vu',
        'source_label' => 'Ministère', 'source_url' => 'http://exemple.cg',
    ])->assertSessionHasErrors('source_url')->assertSessionDoesntHaveErrors(['issued_on', 'evidence']);

    $this->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'agrements']), [
        'program_id' => $this->formation->id,
        'kind' => 'agrement',
        'reference' => 'Arrêté nº 2025-44',
        'evidence' => 'document_vu',
        'issued_on' => '2025-05-12',
        'source_label' => 'Ministère de l’Enseignement',
        'source_url' => 'https://enseignement.cg/arrete-44',
    ])->assertRedirect();

    $item = CampusSectionProposal::sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();

    $this->get($this->site->adressePublique().'/')->assertOk()
        ->assertSeeText('Arrêté nº 2025-44')
        ->assertSeeText('Ministère de l’Enseignement');

    $cle = ContenuRubrique::cleAgrement($this->site->refresh()->accreditations[0]);
    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.retirer', [$this->mandat, $this->site, 'agrements']), ['cible' => $cle])
        ->assertRedirect();
    $retrait = CampusSectionProposal::query()->where('operation', 'retirer')->sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $retrait]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $retrait]), ['revision' => 2])->assertRedirect();

    expect($this->site->refresh()->accreditations)->toBe([]);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Arrêté nº 2025-44');
});

test('cycle complet actualités : accord exigé en admin assisté, confirmation de l’école, publication et retrait', function () {
    $relecteur = agentInterne('relecteur');
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');
    $confirmer = fn (CampusSectionProposal $item) => $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.agir', [$this->mandat, $this->site, $item]), ['geste' => 'confirmer', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();

    // En admin assisté, accord daté obligatoire
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur));
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'actualites']), [
        'kind' => 'rentree', 'title' => 'Portes ouvertes', 'body' => 'Visite des salles samedi.', 'published_on' => $this->jour,
    ])->assertSessionHasErrors('accord_le');

    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'actualites']), [
        'kind' => 'rentree',
        'title' => 'Portes ouvertes',
        'body' => 'Visite des salles samedi matin.',
        'published_on' => $this->jour,
        'provided_by_school' => '1',
        'accord_qui' => 'directeur',
        'accord_canal' => 'whatsapp',
        'accord_le' => $this->jour,
    ])->assertRedirect();

    $item = CampusSectionProposal::sole();
    // Ni l'auteur ni un collègue n'approuve à la place de l'école, qui a un compte.
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertForbidden();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertForbidden();
    $confirmer($item);
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertRedirect();

    $this->get($this->site->adressePublique().'/')->assertOk()
        ->assertSeeText('Portes ouvertes')
        ->assertSeeText('Visite des salles samedi matin.');

    // Retrait
    $cle = ContenuRubrique::cleActualite($this->site->refresh()->posts[0]);
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))
        ->post(route('admin.rubriques.retirer', [$this->site, 'actualites']), ['cible' => $cle])->assertRedirect();
    $retrait = CampusSectionProposal::query()->where('operation', 'retirer')->sole();
    $confirmer($retrait);
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $retrait]), ['revision' => 2])->assertRedirect();

    expect($this->site->refresh()->posts)->toBe([]);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertDontSeeText('Portes ouvertes');
});

test('retrait du site remplace les propositions de rubriques en cours et un mandat suspendu bloque la publication', function () {
    $decideur = agentInterne('decideur');
    $publier = agentInterne('publication');

    $this->actingAs($this->mandat->user)
        ->post(route('ecole.rubriques.enregistrer', [$this->mandat, $this->site, 'admissions']), [
            'school_year' => '2026-2027', 'declared_on' => $this->jour,
        ])->assertRedirect();

    $item = CampusSectionProposal::sole();
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertRedirect();

    // Mandat suspendu bloque la publication
    $this->mandat->update(['status' => 'suspendu']);
    $this->actingAs($publier)->withSession(preuveDeSecondFacteur($publier))
        ->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])
        ->assertSessionHasErrors('mandat');

    // Retrait du site clôture la proposition en cours
    app(ChangerPublication::class)->handle($publier, $this->site->id, $this->site->page_version, 'Fermeture demandée', true);
    expect($item->refresh()->status)->toBe('remplacee');
});
