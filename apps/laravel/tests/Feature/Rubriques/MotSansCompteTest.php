<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;

/*
 * Le « Mot de la direction » vient de la direction : tant que l'école n'a pas de compte, NTanova ne propose pas de l'écrire.
 * Un mot déjà en ligne reste, et se retire.
 */

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 700710, 'public_slug' => 'sans-compte']);
    $this->fondateur = agentInterne('fondateur');
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->mot = ['statement_body' => 'Bienvenue dans notre école fictive.', 'statement_stated_on' => ContenuRubrique::jour(), 'source_reference' => 'Appel fictif'];
    $this->adresse = route('admin.rubriques.site', [$this->site, 'mot_direction']);
});

test('aucun écran ne propose d’écrire le mot d’une école sans compte, et l’envoi direct est refusé', function () {
    $this->get(route('admin.catalogue.site', $this->site))->assertOk()->assertDontSeeText('Mot de la direction');
    $this->get(route('admin.rubriques.ma-page', $this->site))->assertOk()->assertDontSeeText('Mot de la direction');
    $this->get(route('admin.rubriques.site', [$this->site, 'identite']))->assertOk()->assertDontSeeText('Mot de la direction');
    $this->get($this->adresse)->assertOk()->assertDontSee('name="statement_body"', false)
        ->assertSeeText('Cette école n’a pas encore de compte. Ce mot vient de sa direction : NTanova ne l’écrit pas à sa place.');

    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasErrors('rubrique');
    expect(CampusSectionProposal::query()->count())->toBe(0);
});

test('un mot déjà en ligne reste et se retire, sans pouvoir se réécrire', function () {
    $this->site->forceFill(['statement_body' => 'Un ancien mot fictif.', 'statement_stated_on' => '2026-10-01'])->save();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText('Un ancien mot fictif.');
    $this->get(route('admin.catalogue.site', $this->site))->assertOk()->assertSeeText('Mot de la direction');
    $this->get($this->adresse)->assertOk()->assertSeeText('Un ancien mot fictif.')->assertSeeText('Demander le retrait')->assertDontSee('name="statement_body"', false);
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasErrors('rubrique');
    $this->post(route('admin.rubriques.retirer', [$this->site, 'mot_direction']), ['cible' => 'mot'])->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->sole()->operation)->toBe('retirer');
});

test('dès que l’école a un compte, NTanova peut lui préparer ce mot', function () {
    SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->get($this->adresse)->assertOk()->assertSee('name="statement_body"', false);
    $this->post(route('admin.rubriques.enregistrer', [$this->site, 'mot_direction']), $this->mot)->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->sole()->status)->toBe('a_confirmer');
});
