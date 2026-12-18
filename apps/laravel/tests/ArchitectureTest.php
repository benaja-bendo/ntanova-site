<?php

declare(strict_types=1);

// Les frontières qu'un agent ne doit pas franchir, vérifiées à chaque `composer test`.
// Rangement et rôles : .ai/guidelines/ntanova/00-cadre.md.

arch()->preset()->php();
arch()->preset()->security();
// Écarts voulus : le métier range ses enums avec son domaine (App\Metier\Annuaire\Niveau), pas dans App\Enums ; les
// modèles Eloquent et les erreurs d'une source vivent avec elle (App\Infrastructure\Postgres, App\Infrastructure\Supabase),
// seul endroit où une requête est permise.
arch()->preset()->laravel()->ignoring(['App\Metier', 'App\Infrastructure']);

arch('le métier ignore Laravel, HTTP, l’infrastructure et les fournisseurs')
    ->expect('App\Metier')
    ->not->toUse([
        'Illuminate',
        'Carbon',
        'Symfony',
        'Supabase',
        'GuzzleHttp',
        'Psr\Http',
        'App\Http',
        'App\Infrastructure',
        'App\Routing',
        'App\Actions',
        'App\Policies',
        'App\Providers',
        'App\Services',
    ]);

arch('le métier n’appelle aucune fonction de Laravel')
    ->expect('App\Metier')
    ->not->toUse([
        'abort', 'abort_if', 'abort_unless', 'app', 'auth', 'cache', 'collect', 'config', 'cookie', 'dispatch',
        'event', 'info', 'logger', 'now', 'redirect', 'request', 'resolve', 'response', 'route', 'session',
        'storage_path', 'to_route', 'today', 'trans', 'url', 'view', '__',
    ]);

// Pest ne voit ni les classes et fonctions natives de PHP (PDO, cURL), ni un nom qui n'existe pas encore
// (App\Infrastructure\Supabase avant son premier fichier) : ce relevé lexical couvre ces deux trous.
it('le métier n’ouvre aucune connexion et ne nomme pas Supabase', function () {
    $interdits = ['pdo', 'pdostatement', 'mysqli', 'curl_init', 'curl_exec', 'fsockopen', 'stream_socket_client', 'file_get_contents', 'fopen'];
    $fichiers = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/app/Metier', FilesystemIterator::SKIP_DOTS));
    $trouves = [];

    foreach ($fichiers as $fichier) {
        foreach (PhpToken::tokenize((string) file_get_contents($fichier->getPathname())) as $jeton) {
            if (! $jeton->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                continue;
            }
            $nom = strtolower(ltrim($jeton->text, '\\'));
            if (in_array($nom, $interdits, true) || str_starts_with($nom, 'pg_') || str_contains($nom, 'supabase')) {
                $trouves[] = $fichier->getFilename().' : '.$jeton->text;
            }
        }
    }

    expect($trouves)->toBe([]);
});

arch('les contrôleurs, le garde et les Policies passent par les interfaces du métier')
    ->expect(['App\Http', 'App\Policies'])
    ->not->toUse(['App\Infrastructure', 'Illuminate\Http\Client', 'Illuminate\Support\Facades\Http']);

arch('les requêtes vivent dans l’infrastructure')
    ->expect('App')
    ->not->toUse([
        'Illuminate\Database\Eloquent',
        'Illuminate\Database\Query',
        'Illuminate\Http\Client',
        'Illuminate\Support\Facades\Http',
    ])
    // AppServiceProvider appelle Model::preventLazyLoading() : aucune requête.
    ->ignoring(['App\Infrastructure', 'App\Providers\AppServiceProvider']);

arch('hors infrastructure, seules les Actions ouvrent une transaction')
    ->expect('App')
    ->not->toUse('Illuminate\Support\Facades\DB')
    // AppServiceProvider appelle DB::prohibitDestructiveCommands() : aucune requête.
    ->ignoring(['App\Infrastructure', 'App\Actions', 'App\Providers\AppServiceProvider']);

arch('les classes sont finales, sauf les bases à étendre')
    ->expect('App')
    ->classes()
    ->toBeFinal()
    ->ignoring('App\Http\Controllers\Controller');
