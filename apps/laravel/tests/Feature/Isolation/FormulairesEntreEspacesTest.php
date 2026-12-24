<?php

use App\Support\DestinationsFormulaires;
use Illuminate\Support\Facades\Route;

function troisAdresses(string $site = 'https://ntanova.test'): void
{
    $hote = parse_url($site, PHP_URL_HOST);
    config(['app.url' => $site, 'espaces.hotes' => ['site' => $hote, 'ecole' => 'ecole.'.$hote, 'relais' => 'relais.'.$hote]]);
}

function regleFormulaires(string $entete): string
{
    preg_match('/(?:^|; )form-action ([^;]+)(?:;|$)/', $entete, $trouve);

    return $trouve[1] ?? '';
}

it('laisse chaque espace revenir seulement vers les adresses de la connexion', function (string $hote, string $regle) {
    troisAdresses();
    config(['services.google' => ['enabled' => true, 'client_id' => 'essai', 'client_secret' => 'essai', 'redirect' => '/connexion/google/retour']]);
    expect(DestinationsFormulaires::pour($hote))->toBe($regle);

    config(['services.google.enabled' => false]);
    expect(DestinationsFormulaires::pour($hote))->toBe($regle);
})->with([
    'le site ouvre et ferme les deux espaces' => ['ntanova.test', "'self' https://ecole.ntanova.test https://relais.ntanova.test"],
    'l’école se reconnecte par le site et ferme la collecte' => ['ecole.ntanova.test', "'self' https://ntanova.test https://relais.ntanova.test"],
    'le relais se reconnecte par le site' => ['relais.ntanova.test', "'self' https://ntanova.test"],
    'une adresse inconnue n’ouvre rien' => ['ailleurs.test', "'self'"],
]);

it('reprend le port et le protocole du site, et rien quand il n’y a qu’une adresse', function () {
    troisAdresses('http://ntanova.localhost:2227');
    expect(DestinationsFormulaires::pour('relais.ntanova.localhost'))->toBe("'self' http://ntanova.localhost:2227");
    config(['espaces.hotes' => []]);
    expect(DestinationsFormulaires::pour('ntanova.localhost'))->toBe("'self'");
});

it('envoie la règle avec les pages, sans jamais citer l’adresse demandée par le visiteur', function () {
    troisAdresses();
    // Les tests démarrent sans noms d'hôtes : déclarer les seules adresses que le bandeau nomme.
    foreach (['ecole.entree', 'relais'] as $nom) {
        Route::get('/essai/'.$nom, fn () => null)->name($nom);
    }
    Route::getRoutes()->refreshNameLookups();
    $entete = (string) $this->get('https://ntanova.test/login')->assertOk()->headers->get('Content-Security-Policy');
    expect(regleFormulaires($entete))->toBe("'self' https://ecole.ntanova.test https://relais.ntanova.test")
        ->and($entete)->not->toContain('*');

    $this->get('https://ailleurs.test/login')->assertStatus(421)->assertDontSee('ailleurs.test');
    // Une page publique n'a que sa propre recherche : elle n'ouvre rien de plus.
    expect(regleFormulaires((string) $this->get('https://ntanova.test/ecoles/')->assertOk()->headers->get('Content-Security-Policy')))->toBe("'self'");
});
