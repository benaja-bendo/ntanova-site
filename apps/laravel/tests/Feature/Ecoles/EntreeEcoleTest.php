<?php

use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\IdentiteEcole;

test('le seul rôle actif ouvre son espace sans choix intermédiaire', function () {
    $site = Campus::factory()->create(['label' => 'Rive']);
    $compte = User::factory()->create();
    $mandat = SchoolMembership::factory()->gestionnaire($site)->for($compte)->create();
    SchoolMembership::factory()->directeurDuSite($site)->for($compte)->suspendu()->create();
    $this->actingAs($compte)->get(route('ecole.choisir', $site->institution))->assertRedirect(route('ecole.espace', $mandat));
    $this->get(route('ecole.espace', $mandat))->assertOk()->assertSee('Rive')->assertDontSee('Changer de fonction')->assertDontSee('Changer d’établissement');
});

test('la palette reste lisible et un emblème inconnu est sans effet', function () {
    $site = Campus::factory()->create();
    $site->institution->forceFill(['brand_colour' => '#fcfcfc', 'emblem' => 'inconnu']);
    $clair = new IdentiteEcole($site->institution);
    expect($clair->couleur)->toBe('#fcfcfc')->and($clair->encre)->toBe('#000000')->and($clair->pirogue)->toBeFalse();
    $site->institution->forceFill(['brand_colour' => '#004488', 'emblem' => 'pirogue']);
    $fonce = new IdentiteEcole($site->institution);
    expect($fonce->encre)->toBe('#ffffff')->and($fonce->pirogue)->toBeTrue();
    $site->institution->forceFill(['brand_colour' => 'red;background:url(ailleurs)']);
    expect((new IdentiteEcole($site->institution))->couleur)->toBe('#475569');
});

test('le choix entre deux fonctions ne mélange ni les sites ni les droits', function () {
    $sud = Campus::factory()->create(['label' => 'En bas', 'city' => 'Brazzaville']);
    $nord = Campus::factory()->for($sud->institution)->create(['label' => 'En haut', 'city' => 'Pointe-Noire']);
    $direction = SchoolMembership::factory()->directeurDuSite($sud)->create();
    $page = SchoolMembership::factory()->gestionnaire($nord)->for($direction->user)->create();
    $this->actingAs($direction->user)->get(route('ecole.choisir', $sud->institution))->assertOk()
        ->assertSee('En bas (Brazzaville)')->assertSee('En haut (Pointe-Noire)')->assertDontSee('Changer d’établissement');
    $this->get(route('ecole.espace', $page))->assertSee('Changer de fonction')->assertDontSee('En bas');
    $this->get(route('ecole.espace', $direction))->assertSee('En bas')->assertDontSee('En haut');
    // Les gestes de la direction sont rangés dans « Plus ».
    $this->get(route('ecole.plus', $page))->assertOk()->assertDontSee('Inviter un gestionnaire');
    $this->get(route('ecole.plus', $direction))->assertOk()->assertSee('Inviter un gestionnaire');
});
