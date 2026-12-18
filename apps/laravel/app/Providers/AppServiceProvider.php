<?php

namespace App\Providers;

use App\Infrastructure\CatalogueFictif;
use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CataloguePublic::class, CatalogueFictif::class);
    }

    public function boot(): void
    {
        // Le pilote ne lit que les exemples locaux. Aucun fournisseur externe.
        Http::preventStrayRequests();
        DB::prohibitDestructiveCommands();
        config([
            'database.connections' => ['sqlite' => config('database.connections.sqlite')],
            'mail.default' => 'array',
            'queue.default' => 'sync',
        ]);
    }
}
