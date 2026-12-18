<?php

declare(strict_types=1);

namespace App\Providers;

use App\Infrastructure\Fictif\CatalogueFictif;
use App\Infrastructure\Postgres\CataloguePostgres;
use App\Metier\Annuaire\CataloguePublic;
use App\Routing\PortesVersNtanova;
use App\View\Composers\GabaritPublic;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\DevCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use RuntimeException;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CataloguePublic::class, fn () => match (config()->string('ntanova.catalogue')) {
            'fictif' => new CatalogueFictif,
            'postgres' => self::cataloguePostgresLocal(),
            default => throw new InvalidArgumentException('NTANOVA_CATALOGUE vaut fictif ou postgres.'),
        });
        $this->app->bind(PortesVersNtanova::class, fn () => new PortesVersNtanova(
            numeroWhatsApp: config()->string('ntanova.whatsapp'),
            formulairesOuverts: config()->boolean('ntanova.formulaires_ouverts'),
        ));
    }

    /**
     * Pendant la migration, aucun accès distant à la base : le catalogue PostgreSQL ne lit que cette machine. Une base
     * partagée demandera une décision du fondateur, un rôle créé par une migration et une connexion chiffrée.
     */
    private static function cataloguePostgresLocal(): CataloguePostgres
    {
        $hote = config()->string('database.connections.annuaire.host');
        if (! in_array($hote, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException("Le catalogue PostgreSQL ne lit qu’une base locale pendant la migration ({$hote} refusé).");
        }

        return new CataloguePostgres;
    }

    public function boot(): void
    {
        // Pendant la coexistence, supabase/migrations décrit la base : aucune commande Laravel ne la vide ni ne la recrée.
        DB::prohibitDestructiveCommands();

        // Une relation lue sans avoir été chargée lève une erreur hors production : pas de requête par fiche (N+1).
        Model::preventLazyLoading(! $this->app->isProduction());

        // Le verrou pnpm est à la racine du dépôt : `php artisan dev` ne le voit pas, lancerait npm et téléchargerait
        // @laravel/multiplex sans verrou. Le développement passe par `composer dev` (Vite et le serveur PHP, par pnpm).
        DevCommand::prohibit();

        View::composer('components.layouts.public', GabaritPublic::class);
    }
}
