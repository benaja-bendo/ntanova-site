<?php

declare(strict_types=1);

namespace App\Providers;

use App\Routing\GenerateurAdresses;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class AdressesServiceProvider extends ServiceProvider
{
    /**
     * Remplace le générateur d'adresses de Laravel, construit comme dans Illuminate\Routing\RoutingServiceProvider.
     * À relire à chaque montée de version majeure de Laravel ; les tests des adresses le vérifient.
     */
    public function register(): void
    {
        $this->app->singleton('url', function (Application $app): GenerateurAdresses {
            $routes = $app->make('router')->getRoutes();
            $app->instance('routes', $routes);
            $app->rebinding('request', fn (Application $app, Request $request) => $app->make(UrlGenerator::class)->setRequest($request));
            $racineDesFichiers = $app->make('config')->get('app.asset_url');

            return new GenerateurAdresses(
                $routes,
                $app->make(Request::class),
                is_string($racineDesFichiers) ? $racineDesFichiers : null,
            );
        });
    }

    public function boot(): void
    {
        // Le numéro public d'un campus : six chiffres, dans toutes les routes.
        Route::pattern('numero', '[0-9]{6}');
    }
}
