<?php

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\GeoDivision;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\JeuRecherche;

beforeEach(function () {
    JeuRecherche::creer();
});

it('donne dès l’accueil les deux entrées de recherche et les lieux publiés, sans tuile ni session', function () {
    $site = Campus::where('public_number', 700004)->firstOrFail();
    $site->forceFill(['latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'ecole'])->save();
    DB::enableQueryLog();
    $page = $this->get('/')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee('<span class="pays-accueil">Congo-Brazzaville</span>', false)
        ->assertSeeTextInOrder(['Congo-Brazzaville', 'Trouvez une école ou une formation.', 'Un quartier ou un niveau suffit pour commencer.'])
        ->assertSee('action="/ecoles/"', false)->assertSee('name="q"', false)->assertSee('name="ou"', false)
        ->assertSee('name="vue" value="carte"', false)->assertSee('href="/ecoles/brazzaville/"', false)
        ->assertSee('href="/ecoles/pointe-noire/"', false)->assertSee('point-ville')
        ->assertDontSee('maplibre')->assertDontSee('pmtiles')->assertDontSee('carte/')->assertDontSee('tuiles.');
    expect($page->headers->getCookies())->toBeEmpty()
        ->and(DB::getQueryLog())->toHaveCount(3);
    $this->get('/villes/')->assertOk()->assertSee('/ecoles/brazzaville/ouenze/');
    $this->get('/ecoles/brazzaville/ouenze/')->assertOk()->assertSee('700004')->assertDontSee('700002')
        ->assertSee('data-origine="'.url('/ecoles/brazzaville/ouenze').'/"', false);
    $site->forceFill(['publication' => Publication::Retiree, 'retired_at' => now()])->save();
    $this->get('/')->assertOk()->assertDontSee('/ecoles/brazzaville/');
    $this->get('/villes/')->assertOk()->assertDontSee('Ouenzé');
    $this->get('/ecoles/brazzaville/ouenze/')->assertNotFound();
});

it('conserve le slug officiel du quartier et différencie un secteur sans fiche et une adresse inexistante', function () {
    $parent = null;
    $chemin = '';
    foreach (['congo' => 'Congo', 'sangha' => 'Sangha', 'ouesso' => 'Ouesso', 'secteur-un' => 'Secteur un', 'le-port' => 'Le Port'] as $slug => $nom) {
        $chemin .= '/'.$slug;
        $parent = GeoDivision::forceCreate(['parent_id' => $parent?->id, 'level' => substr_count($chemin, '/') - 1, 'name' => $nom,
            'slug' => $slug, 'path' => $chemin, 'kind' => 'localite', 'country_code' => 'CG']);
    }
    $url = '/ecoles/ouesso/secteur-un/le-port/';
    $this->get($url)->assertOk()->assertSee('Aucune fiche publiée ici')->assertSee('noindex')->assertSee('Brazzaville');
    $this->get('/ecoles/ouesso/secteur-un/absent/')->assertNotFound();
    Campus::factory()->publiee()->create(['city' => 'Ouesso', 'district' => 'Secteur un', 'public_slug' => 'unique', 'public_number' => 710002, 'division_id' => $parent->id]);
    $this->get('/ecoles/ouesso/')->assertOk()->assertSee('Secteur un')->assertSee('710002');
    $this->get('/ecoles/ouesso/secteur-un/')->assertOk()->assertSee('Le Port')->assertSee('710002');
    $this->get($url)->assertOk()->assertSee('710002')->assertSee('BreadcrumbList')->assertDontSee('700001');
    $this->get('/ecoles/congo/sangha/ouesso/secteur-un/le-port/')->assertMovedPermanently()->assertHeader('Location', config('app.url').$url);
});

it('redirige en un saut les adresses historiques, sans copier de paramètre privé', function ($ancien, $nouveau) {
    $this->get($ancien)->assertMovedPermanently()->assertHeader('Location', config('app.url').$nouveau);
})->with([
    ['/recherche/?q=anglais&jeton=secret', '/ecoles/?q=anglais'],
    ['/formations/', '/ecoles/'],
    ['/formations/diplome/licence/', '/ecoles/?diplome=licence'],
    ['/autour-de-moi/', '/ecoles/?autour=3'],
    ['/carte/?ecole=700004', '/ecoles/?ecole=700004&vue=carte'],
    ['/ecoles/congo/', '/ecoles/'],
    ['/ecoles/tie-tie/', '/ecoles/pointe-noire/tie-tie/'],
    ['/ecoles/tie-tie/carte/centre/', '/ecoles/?ville=Pointe-Noire&arrondissement=Ti%C3%A9-Ti%C3%A9&vue=carte'],
    ['/ecoles/congo/pointe-noire/pointe-noire/tie-tie/', '/ecoles/pointe-noire/tie-tie/'],
    ['/cartes/congo/pointe-noire/tie-tie/centre/', '/ecoles/pointe-noire/tie-tie/'],
    ['/ecoles/ecole-les-tourterelles-700001/photos/', '/ecoles/ecole-les-tourterelles-700001/#photos'],
]);

it('dit ce que ses compteurs ne comptent pas, et distingue deux sites du même nom', function () {
    $this->get('/villes/')->assertOk()->assertSee('class="vitrine"', false)->assertDontSeeText('pas encore sa ville');
    Campus::factory()->publiee()->create(['city' => null, 'district' => null, 'public_slug' => 'sans-ville', 'public_number' => 710003, 'division_id' => null]);
    $this->get('/villes/')->assertOk()->assertSeeText('1 fiche n’indique pas encore sa ville');
    $this->get('/ecoles/')->assertOk()->assertSee('aria-describedby="ou-700001 numero-700001"', false)
        ->assertSee('id="ou-700001"', false)->assertSee('id="numero-700001"', false);
});
