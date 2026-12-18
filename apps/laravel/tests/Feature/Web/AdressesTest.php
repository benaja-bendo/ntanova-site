<?php

declare(strict_types=1);

use App\Http\Middleware\AjouterBarreFinale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

// Les adresses indexées par Google finissent par « / » : Laravel doit les produire et y renvoyer, sans doublon.

it('produit les adresses de page avec la barre finale', function () {
    expect(route('accueil', absolute: false))->toBe('/')
        ->and(route('ecoles.index', absolute: false))->toBe('/ecoles/')
        ->and(route('ecoles.show', ['slug' => 'exemple', 'numero' => '158427'], false))->toBe('/ecoles/exemple-158427/')
        ->and(route('ecoles.index', ['q' => 'lycée']))->toEndWith('/ecoles/?q=lyc%C3%A9e')
        ->and(url('/pour-les-ecoles'))->toEndWith('/pour-les-ecoles/');
});

it('laisse sans barre les fichiers, la santé et l’API', function () {
    expect(url('/sitemap.xml'))->toEndWith('/sitemap.xml')
        ->and(url('/medias/photo.webp'))->toEndWith('/medias/photo.webp')
        ->and(route('sante', absolute: false))->toBe('/up')
        ->and(route('api.ecoles.show', ['numero' => '158427'], false))->toBe('/api/v1/ecoles/158427');
});

it('renvoie définitivement une adresse sans barre vers la même avec barre', function (string $demande, string $cible) {
    $this->get($demande)->assertStatus(301)->assertRedirect($cible);
})->with([
    'liste' => ['/ecoles', '/ecoles/'],
    'paramètres gardés' => ['/ecoles?q=lycee&page=2', '/ecoles/?q=lycee&page=2'],
    'fiche' => ['/ecoles/groupe-scolaire-exemple-158427', '/ecoles/groupe-scolaire-exemple-158427/'],
]);

it('sert directement l’adresse avec barre, sans renvoi', function () {
    $this->get('/ecoles/')->assertOk();
    $this->head('/ecoles/groupe-scolaire-exemple-158427/')->assertOk();
});

it('ne renvoie jamais vers un autre domaine', function () {
    // « //exemple.com/page » serait lu par le navigateur comme le domaine exemple.com (route attrape-tout à venir).
    $reponse = (new AjouterBarreFinale)->handle(
        Request::create('http://localhost//exemple.com/page'),
        fn () => response('suite'),
    );

    expect($reponse->headers->get('Location'))->not->toStartWith('//')->toEndWith('/exemple.com/page/');
});

it('ne renvoie pas une écriture : le corps serait perdu', function () {
    $this->post('/ecoles')->assertStatus(405);
});

// Vérification d'une adresse e-mail, invitation : Laravel signe le lien puis relit l'adresse sans « / » final.
// La barre ne vaut donc que pour les pages publiques ; une route avec session garde l'adresse de Laravel.
it('garde valides les liens signés des routes hors des pages publiques', function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    Route::get('/essai/lien-signe/{numero}', fn () => 'lien valide')->name('essai.lien-signe')->middleware('signed');
    Route::getRoutes()->refreshNameLookups();

    $adresse = URL::temporarySignedRoute('essai.lien-signe', now()->addHour(), ['numero' => '158427']);

    expect(parse_url($adresse, PHP_URL_PATH))->toBe('/essai/lien-signe/158427');
    $this->get($adresse)->assertOk()->assertSee('lien valide');
});
