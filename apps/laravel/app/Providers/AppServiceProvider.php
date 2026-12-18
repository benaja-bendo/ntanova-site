<?php

declare(strict_types=1);

namespace App\Providers;

use App\Infrastructure\Fictif\CatalogueFictif;
use App\Metier\Annuaire\CataloguePublic;
use App\Routing\PortesVersNtanova;
use App\View\Composers\GabaritPublic;
use Illuminate\Foundation\Console\DevCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CataloguePublic::class, CatalogueFictif::class);
        $this->app->bind(PortesVersNtanova::class, fn () => new PortesVersNtanova(
            numeroWhatsApp: config()->string('ntanova.whatsapp'),
            formulairesOuverts: config()->boolean('ntanova.formulaires_ouverts'),
        ));
    }

    public function boot(): void
    {
        // Pendant la coexistence, supabase/migrations décrit la base : aucune commande Laravel ne la vide ni ne la recrée.
        DB::prohibitDestructiveCommands();

        // Le verrou pnpm est à la racine du dépôt : `php artisan dev` ne le voit pas, lancerait npm et téléchargerait
        // @laravel/multiplex sans verrou. Le développement passe par `composer dev` (Vite et le serveur PHP, par pnpm).
        DevCommand::prohibit();

        View::composer('components.layouts.public', GabaritPublic::class);
    }
}
