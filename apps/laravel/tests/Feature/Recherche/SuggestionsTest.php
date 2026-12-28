<?php

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\Institution;

it('ne suggère que les écoles publiées et leurs enseignements encore ouverts', function () {
    $ecole = Institution::factory()->create(['name' => 'École des Manguiers']);
    $site = Campus::factory()->publiee()->create(['public_number' => 741001, 'public_slug' => 'manguiers', 'institution_id' => $ecole->id]);
    $cycle = $site->cycles()->create(['cycle' => 'primaire']);
    $formation = $site->programs()->create(['cycle' => 'primaire', 'title' => 'Éveil musical']);
    $url = '/suggestions.json?champ=q&terme=';
    $this->getJson($url.'mang')->assertOk()->assertJsonPath('0.valeur', $ecole->name)
        ->assertJsonCount(2, '0')->assertHeader('X-Robots-Tag', 'noindex');
    $this->getJson($url.'prim')->assertJsonPath('0.valeur', 'Primaire');
    $this->getJson($url.'eveil')->assertJsonPath('0.valeur', $formation->title);
    $formation->forceFill(['retired_at' => now()])->save();
    $this->getJson($url.'eveil')->assertExactJson([]);
    $cycle->forceFill(['retired_at' => now()])->save();
    $this->getJson($url.'prim')->assertExactJson([]);
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    $this->getJson($url.'mang')->assertExactJson([]);
});

it('distingue deux quartiers homonymes et retrouve uniquement le site de la ville choisie', function () {
    foreach (['Brazzaville', 'Pointe-Noire'] as $i => $ville) {
        Campus::factory()->publiee()->create(['public_number' => 741002 + $i, 'public_slug' => 'marche-'.$i, 'city' => $ville, 'district' => null, 'neighbourhood' => 'Marché']);
    }
    Campus::factory()->create(['city' => 'Invisible', 'neighbourhood' => 'Marché']);
    $url = '/suggestions.json?champ=ou&terme=marche';
    $choix = $this->getJson($url)->assertOk()->assertJsonCount(2)->assertDontSee('Invisible')->json();
    foreach ($choix as $option) {
        $this->get('/ecoles/?'.http_build_query(['ou' => $option['valeur']]))->assertOk()->assertSeeText('1 résultat');
    }
    $this->get('/')->assertDontSee('Invisible')->assertSeeInOrder(['Signaler une école', 'Retrouver ma fiche']);
});

it('refuse une suggestion mal formée', function (string $parametres) {
    $this->getJson('/suggestions.json?'.$parametres)->assertBadRequest();
})->with(['champ=nom', 'champ=q&terme[]=a', 'champ=ou&terme='.str_repeat('a', 121)]);
