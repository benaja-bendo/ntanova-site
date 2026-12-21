<?php

use App\Enums\Publication;
use App\Models\Campus;

it('garde le pilote hors des moteurs et ne liste que les fiches et les lieux publiés dans la cible', function () {
    $site = Campus::factory()->publiee()->create(['city' => 'Ouesso', 'public_number' => 712345, 'public_slug' => 'institut']);
    config(['espaces.simulation' => true, 'annuaire.indexable' => true]);
    $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /')->assertDontSee('Sitemap');
    $this->get('/sitemap.xml')->assertOk()->assertDontSee('712345');
    $this->get('/llms.txt')->assertOk()->assertDontSee('712345');
    config(['espaces.simulation' => false]);
    $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: '.url('/sitemap.xml'));
    $contenu = $this->get('/sitemap.xml')->assertOk()->assertSee('/ecoles/ouesso/')->assertSee('/ecoles/institut-712345/')
        ->assertDontSee('mon-compte')->assertDontSee('admin')->assertDontSee('demo')->assertDontSee('guide-relais')->getContent();
    expect(simplexml_load_string($contenu))->not->toBeFalse();
    $this->get('/llms.txt')->assertOk()->assertSee('712345');
    $this->get('/.well-known/security.txt')->assertOk()->assertSee('Contact:')->assertSee('Expires:');
    $this->get('/ecoles/?q=anglais')->assertOk()->assertSee('name="robots" content="noindex"', false);
    $this->get('/ecoles/')->assertOk()->assertDontSee('name="robots" content="noindex"', false);
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    foreach (['/sitemap.xml', '/llms.txt'] as $url) {
        $this->get($url)->assertDontSee('712345')->assertDontSee('ouesso');
    }
});

it('produit les aperçus et le QR à la demande sans maintenir de copie publique après retrait', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 712346, 'public_slug' => 'ecole-test']);
    $image = '/partage/ecoles/ecole-test-712346.png';
    $qr = '/partage/qr/712346.svg';
    $this->get($site->adressePublique())->assertOk()->assertSee($image);
    foreach (['/partage/ntanova.png', $image] as $url) {
        $png = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->getContent();
        expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([1200, 630]);
    }
    $this->get($qr)->assertOk()->assertSee('<svg', false);
    $this->get('/partage/affiche/712346/')->assertNotFound();
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    $this->get($qr)->assertNotFound();
    $this->get($image)->assertNotFound();
});
