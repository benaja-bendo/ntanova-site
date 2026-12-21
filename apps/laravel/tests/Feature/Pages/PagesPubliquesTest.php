<?php

use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;
use Dom\HTMLDocument;

it('ne crée pas de session, même si le visiteur possède un compte, et écarte les options de l’adresse canonique', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 812345, 'public_slug' => 'les-manguiers']);
    $url = $site->adressePublique().'/';
    $this->actingAs($personne = User::factory()->create());
    $reponse = $this->get($url.'?depuis=prive&lat=42')
        ->assertOk()->assertHeaderMissing('Set-Cookie')->assertDontSee($personne->email)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSee('<link rel="canonical" href="'.$url.'">', false)
        ->assertDontSee('depuis=prive')->assertDontSee('lat=42');

    expect($reponse->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/ecoles/')->assertOk()->assertHeaderMissing('Set-Cookie');
    $this->get('/')->assertOk()->assertHeaderMissing('Set-Cookie');
});

it('présente le repère avant un trajet incertain et ne fabrique ni visite ni tarif', function () {
    $ecole = Institution::factory()->create(['name' => 'École <script>alert("essai")</script>']);
    $site = Campus::factory()->for($ecole)->publiee()->create([
        'public_slug' => 'les-rives', 'public_number' => 812346, 'district' => 'Moungali',
        'city' => 'Brazzaville', 'landmark' => 'Face au marché fictif',
        'latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'carte_en_ligne',
    ]);
    $html = $this->get($site->adressePublique().'/')->assertOk()
        ->assertSeeText($ecole->name)->assertDontSee('<script>alert(', false)
        ->assertSeeText('Face au marché fictif')->assertSeeInOrder(['Entrée à confirmer', 'Voir le repère'])
        ->assertDontSee('Horaires non renseignés')->assertDontSee('FCFA')->assertDontSee('tel:', false)
        ->assertDontSee('Fiche confirmée')->getContent();
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($doc->querySelectorAll('h1'))->toHaveCount(1);
    $donnees = json_decode($doc->querySelector('script[type="application/ld+json"]')->textContent, true, flags: JSON_THROW_ON_ERROR);
    expect($donnees['name'])->toBe($ecole->name);
});

it('relie les implantations publiées du même établissement sans transférer un repère', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 812347, 'public_slug' => 'centre', 'label' => 'Site Centre']);
    $autre = Campus::factory()->for($site->institution)->publiee()->create(['public_number' => 812348, 'public_slug' => 'rive', 'label' => 'Site Rive', 'landmark' => 'Repère distinct']);
    Campus::factory()->for($site->institution)->create(['label' => 'Implantation confidentielle']);
    $this->get($site->adressePublique().'/')->assertOk()->assertSee($autre->adressePublique().'/')
        ->assertSee('Site Rive')->assertDontSee('Implantation confidentielle')->assertDontSee('Repère distinct');
    $this->get('/ecoles/812347/?formation=anglais-1&lat=3')->assertFound()
        ->assertRedirect($site->adressePublique().'/?formation=anglais-1');
});
