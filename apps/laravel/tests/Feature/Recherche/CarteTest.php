<?php

use App\Enums\Publication;
use App\Http\Controllers\CarteController;
use App\Models\Campus;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\JeuRecherche;

it('sépare les sites sans position et retire simultanément une page de la liste et de la carte', function () {
    JeuRecherche::creer();
    $site = Campus::where('public_number', 700004)->firstOrFail();
    $site->forceFill(['latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'ecole', 'signboard_phone' => '242060000000'])->save();
    $reponse = $this->get('/carte/ecoles.geojson?ville=Brazzaville')->assertOk()->assertHeader('X-Robots-Tag', 'noindex')
        ->assertJsonPath('features.0.geometry.coordinates', [15.28, -4.25])
        ->assertJsonPath('features.0.properties.approximatif', true)
        ->assertDontSee($site->id)->assertDontSee('242060000000');
    expect($reponse->json('total'))->toBe(1 + count($reponse->json('horsCarte')));
    $this->get('/recherche.json')->assertOk()->assertSee('700004')->assertDontSee('242060000000');
    $this->get('/carte/ecoles.geojson?cadre=10,-5,12,-4')->assertOk()->assertJsonPath('total', 0);
    $this->get('/carte/ecoles.geojson?cadre=10,-5,12,NaN')->assertBadRequest();
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    foreach (['/carte/ecoles.geojson', '/recherche.json', '/ecoles/?vue=carte'] as $url) {
        $this->get($url)->assertOk()->assertDontSee('700004');
    }
});

it('ne limite pas les positions à la première page et ne transmet pas les coordonnées du lecteur', function () {
    Campus::factory()->publiee()->count(15)->sequence(fn ($s) => ['public_number' => 732000 + $s->index, 'public_slug' => 'ecole'])->create(['latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'ecole']);
    $this->get('/carte/ecoles.geojson?page=2')->assertOk()->assertJsonCount(15, 'features');
    $this->get('/ecoles/?vue=carte&rayon=3000&lat=18.000001&lon=3.000001')->assertOk()
        ->assertSee('data-exploration')->assertSee('data-liste')->assertDontSee('18.000001')->assertDontSee('3.000001');
    $this->get('/ecoles/')->assertDontSee('data-exploration');
    $this->get('/carte/autre.json')->assertNotFound();
});

it('sert le fond PMTiles en requêtes partielles (HTTP 206) et active les tuiles locales ou R2', function () {
    Storage::fake('local');
    Campus::factory()->publiee()->create(['public_number' => 732999, 'public_slug' => 'ecole-carte', 'latitude' => -4.25, 'longitude' => 15.28]);

    $this->get('/carte/congo.pmtiles')->assertNotFound();
    $this->get('/ecoles/?vue=carte')->assertOk()
        ->assertSee('data-rues="0"', false)
        ->assertSee('© les contributeurs d’OpenStreetMap', false);

    Storage::disk('local')->put(CarteController::TUILES, str_repeat('PMTilesData12345', 16));
    $pageLocale = $this->get('/ecoles/?vue=carte')->assertOk()
        ->assertSee('data-rues="1"', false)
        ->assertSee('data-tuiles="/carte/congo.pmtiles"', false)
        ->assertSee('La carte se charge. La liste, plus bas, est déjà prête.');
    expect($pageLocale->headers->get('Content-Security-Policy'))->toContain("connect-src 'self';")
        ->and($pageLocale->headers->get('Cache-Control'))->toContain('no-store');

    $partiel = $this->withHeaders(['Range' => 'bytes=0-63'])->get('/carte/congo.pmtiles');
    $partiel->assertStatus(206)
        ->assertHeader('Accept-Ranges', 'bytes')
        ->assertHeader('Content-Range', 'bytes 0-63/256')
        ->assertHeader('X-Robots-Tag', 'noindex');
    $etag = $partiel->headers->get('ETag');
    expect($etag)->not->toBeNull()
        ->and($partiel->headers->get('Cache-Control'))->toContain('public')
        ->and($partiel->headers->get('Cache-Control'))->toContain('max-age=86400')
        ->and(strlen($partiel->streamedContent()))->toBe(64);

    $this->withHeaders(['Range' => 'bytes=0-63', 'If-None-Match' => (string) $etag])
        ->get('/carte/congo.pmtiles')
        ->assertStatus(304);

    $this->withHeaders(['Range' => 'bytes=0-63', 'If-None-Match' => '"obsolete"'])
        ->get('/carte/congo.pmtiles')
        ->assertStatus(206);

    config(['espaces.tuiles_url' => 'https://tuiles.ntanova.com/congo.pmtiles']);
    $pageExterne = $this->get('/ecoles/?vue=carte')->assertOk()
        ->assertSee('data-tuiles="https://tuiles.ntanova.com/congo.pmtiles"', false);
    expect($pageExterne->headers->get('Content-Security-Policy'))
        ->toContain("connect-src 'self' https://tuiles.ntanova.com;");
});
