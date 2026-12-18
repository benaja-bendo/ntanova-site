<?php

declare(strict_types=1);

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\PileJetable;

/*
 * Lot 10 bis : les sessions sur un vrai serveur PHP à quatre processus (`php artisan serve`), branché sur la pile
 * éphémère, avec de vrais cookies : requêtes simultanées pendant le renouvellement du jeton, cookies, CSRF. Le serveur
 * renouvelle ici le jeton à chaque requête (`NTANOVA_MARGE_DE_RENOUVELLEMENT`), pour que chaque requête le fasse.
 * Sans `NTANOVA_RECETTE_JETON`, sautés.
 */

const SERVEUR = 'http://127.0.0.1:8019';

beforeEach(function () {
    if (! PileJetable::disponible()) {
        $this->markTestSkipped('Pile éphémère absente : node outils/recette/donnees-laravel.mjs --garder');
    }
    PileJetable::brancher();
    Http::allowStrayRequests([PileJetable::etat()['API_URL'].'/*', SERVEUR.'/*']);
    $etat = PileJetable::etat();
    $this->serveur = Process::path(base_path())->env([
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'false',
        'PHP_CLI_SERVER_WORKERS' => '4',
        'SESSION_DRIVER' => 'file',
        'CACHE_STORE' => 'file',
        'NTANOVA_CATALOGUE' => 'fictif',
        'NTANOVA_COMPTES' => 'supabase',
        'NTANOVA_DONNEES_URL' => $etat['API_URL'],
        'NTANOVA_DONNEES_CLE_PUBLIQUE' => $etat['PUBLISHABLE_KEY'],
        'NTANOVA_MARGE_DE_RENOUVELLEMENT' => '100000',
    ])->start(['php', 'artisan', 'serve', '--host=127.0.0.1', '--port=8019', '--no-reload']);
    $pret = false;
    for ($essai = 0; $essai < 50 && ! $pret; $essai++) {
        usleep(200_000);
        try {
            $pret = Http::timeout(1)->get(SERVEUR.'/up')->status() === 204;
        } catch (Throwable) {
        }
    }
    expect($pret)->toBeTrue('Le serveur PHP d’essai ne démarre pas.');
    $this->comptes = [];
});

afterEach(function () {
    if (isset($this->serveur)) {
        $this->serveur->stop(2);
    }
    foreach ($this->comptes ?? [] as $id) {
        PileJetable::supprimerCompte($id);
    }
});

/** Le cookie de session d'une réponse (nom => valeur), pour le renvoyer comme un navigateur. @return array<string, string> */
function cookiesDe(Response $reponse): array
{
    $cookies = [];
    foreach ($reponse->cookies()->toArray() as $c) {
        $cookies[$c['Name']] = $c['Value'];
    }

    return $cookies;
}

/** Connexion par le formulaire, comme un navigateur : rend les cookies de la session ouverte. @return array<string, string> */
function seConnecterSurLeServeur(string $courriel, string $motDePasse): array
{
    $page = Http::withoutRedirecting()->get(SERVEUR.'/connexion');
    preg_match('/name="_token" value="([^"]+)"/', $page->body(), $jeton);
    $connexion = Http::withoutRedirecting()->asForm()
        ->withCookies(cookiesDe($page), '127.0.0.1')
        ->post(SERVEUR.'/connexion', ['_token' => $jeton[1] ?? '', 'courriel' => $courriel, 'mot_de_passe' => $motDePasse]);
    expect($connexion->status())->toBe(302)->and($connexion->header('Location'))->toEndWith('/compte');

    return cookiesDe($page) === [] ? cookiesDe($connexion) : array_merge(cookiesDe($page), cookiesDe($connexion));
}

it('renouvelle une seule fois à la fois quand plusieurs requêtes arrivent ensemble', function () {
    $compte = PileJetable::compteJetable();
    $this->comptes[] = $compte['id'];
    $cookies = seConnecterSurLeServeur($compte['courriel'], $compte['motDePasse']);

    $reponses = Http::pool(fn (Pool $pool) => array_map(
        fn (int $i) => $pool->as("r{$i}")->withoutRedirecting()->withCookies($cookies, '127.0.0.1')->get(SERVEUR.'/compte'),
        range(1, 6),
    ));
    foreach ($reponses as $nom => $reponse) {
        expect($reponse instanceof Response ? $reponse->status() : $reponse)->toBe(200, "{$nom} n’a pas abouti");
    }

    // Chaque jeton de renouvellement n'a servi qu'une fois : une chaîne, jamais deux enfants pour un même parent.
    $doubles = PileJetable::sql("select count(*) from (select parent from auth.refresh_tokens where user_id = '{$compte['id']}' and parent is not null group by parent having count(*) > 1) d");
    $chaine = PileJetable::sql("select count(*) from auth.refresh_tokens where user_id = '{$compte['id']}'");
    expect(trim($doubles))->toBe('0')
        ->and((int) trim($chaine))->toBe(7);

    // La session reste ouverte après la rafale.
    expect(Http::withoutRedirecting()->withCookies($cookies, '127.0.0.1')->get(SERVEUR.'/compte')->status())->toBe(200);
});

it('pose un cookie de session HttpOnly et SameSite=Lax, mais aucun sur une page publique', function () {
    $connexion = Http::get(SERVEUR.'/connexion');
    $publique = Http::get(SERVEUR.'/mentions-legales/');

    $session = collect($connexion->headers()['Set-Cookie'] ?? [])->first(fn (string $c) => str_contains($c, 'session'));
    expect($session)->toContain('httponly')->toContain('samesite=lax')
        ->and($publique->status())->toBe(200)
        ->and($publique->headers()['Set-Cookie'] ?? [])->toBe([]);
});

it('refuse un envoi de formulaire sans jeton CSRF, ou venu d’un autre site', function () {
    $page = Http::get(SERVEUR.'/connexion');
    $cookies = cookiesDe($page);

    $sansJeton = Http::withoutRedirecting()->asForm()->withCookies($cookies, '127.0.0.1')
        ->post(SERVEUR.'/connexion', ['courriel' => 'rose@recette.invalid', 'mot_de_passe' => 'x']);
    $autreSite = Http::withoutRedirecting()->asForm()->withCookies($cookies, '127.0.0.1')
        ->withHeaders(['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://ailleurs.example'])
        ->post(SERVEUR.'/deconnexion');

    expect($sansJeton->status())->toBeIn([403, 419])
        ->and($autreSite->status())->toBeIn([403, 419]);
});
