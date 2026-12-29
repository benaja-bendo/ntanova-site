<?php

use App\Models\Campus;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\SourceSupabaseDeTest as Source;

test('les adresses historiques aboutissent à la bonne fiche puis cessent de la servir au retrait', function () {
    $source = Source::preparer();
    $ecole = Source::etablissement($source, ['name' => 'Collège des Lucioles']);
    $site = Source::site($source, $ecole, ['publication' => 'publiee', 'public_number' => 630001, 'slug' => 'lucioles']);
    Source::site($source, $ecole, ['publication' => 'publiee', 'public_number' => 630002, 'slug' => 'voisin']);
    $adresses = ['congo/pointe-noire/tie-tie/lucioles', 'tie-tie/lucioles', 'ngoyo/lucioles', 'ancien-nom-630001'];
    foreach ($adresses as $adresse) {
        $source->table('public_campus_address_resolutions')->insert([
            'address_path' => $adresse, 'kind' => str_contains($adresse, '/') ? 'geographique' : 'numerotee',
            'lookup_slug' => str_contains($adresse, '/') ? 'lucioles' : 'ancien-nom', 'target_number' => 630001, 'target_slug' => 'lucioles',
        ]);
    }

    expect(lancerLaReprise(['--ecrire' => true])[0])->toBe(0);
    $this->assertDatabaseCount('campus_aliases', 4);
    foreach ($adresses as $adresse) {
        $this->get("/ecoles/$adresse/?classe=primaire")->assertMovedPermanently()
            ->assertHeader('Location', url('/ecoles/lucioles-630001').'/?classe=primaire');
    }
    $this->get('/ecoles/lucioles-630001/')->assertOk()->assertSee('Collège des Lucioles');
    DB::table('campuses')->where('id', $site)->update(['publication' => 'retiree', 'retired_at' => now()]);
    expect(lancerLaReprise(['--ecrire' => true, '--reprendre' => true])[0])->toBe(1);
    foreach ([...$adresses, 'lucioles-630001', '630001'] as $adresse) {
        $this->get("/ecoles/$adresse/")->assertNotFound()->assertDontSee('Collège des Lucioles');
    }
    $this->get('/ecoles/voisin-630002/')->assertOk()->assertSee('Collège des Lucioles');
    expect(Campus::query()->publiques()->count())->toBe(1);
});

test('la présence en base ne garantit pas la résolution d’un ancien préfixe hors des routes', function () {
    $source = Source::preparer();
    $site = Source::site($source, Source::etablissement($source), ['publication' => 'publiee', 'public_number' => 630001, 'slug' => 'lieu-1']);
    $source->table('public_campus_address_resolutions')->insert([
        'address_path' => 'cg/zone/lieu-1', 'kind' => 'geographique', 'lookup_slug' => 'lieu-1',
        'target_number' => 630001, 'target_slug' => 'lieu-1',
    ]);
    [$code, $sortie] = lancerLaReprise(['--ecrire' => true]);
    expect($code)->toBe(0);
    $this->assertDatabaseHas('campus_aliases', ['campus_id' => $site, 'address_path' => 'cg/zone/lieu-1']);
    $this->get('/ecoles/cg/zone/lieu-1/')->assertNotFound();
    expect($sortie)->toMatch('/Adresses à vérifier hors des routes historiques +1/')->not->toContain('cg/zone/');
});
