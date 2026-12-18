<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Auth\GardeDeSession;
use App\Http\Auth\PersonneConnectee;
use App\Infrastructure\Fictif\CatalogueFictif;
use App\Infrastructure\Postgres\BaseComptes;
use App\Infrastructure\Postgres\CataloguePostgres;
use App\Infrastructure\Postgres\ComptesLaravel;
use App\Infrastructure\Postgres\HorairesPostgres;
use App\Infrastructure\Postgres\InvitationsPostgres;
use App\Infrastructure\Postgres\SecuritePostgres;
use App\Infrastructure\Supabase\AccesParLaBase;
use App\Infrastructure\Supabase\AuthSupabase;
use App\Infrastructure\Supabase\DataApi;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\ConnexionGoogle;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\InvitationsRecues;
use App\Metier\Acces\RelectureDesAcces;
use App\Metier\Acces\SecuriteDuCompte;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use App\Metier\Annuaire\CataloguePublic;
use App\Routing\PortesVersNtanova;
use App\View\Composers\GabaritPublic;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Console\DevCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
        $this->app->singleton(DataApi::class, fn () => self::dataApiLocale());
        $this->app->singleton(BaseComptes::class, function (): BaseComptes {
            if (! $this->app->environment('local', 'testing')) {
                throw new ServiceDIdentiteIndisponible;
            }

            return new BaseComptes(config('ntanova.comptes.cle') === '' ? '' : config()->string('ntanova.comptes.mdp'), config()->integer('ntanova.comptes.port'));
        });
        $this->app->singleton(ComptesLaravel::class, fn () => new ComptesLaravel($this->app->make(BaseComptes::class), config()->string('ntanova.comptes.cle')));
        $this->app->bind(SecuriteDuCompte::class, fn () => new SecuritePostgres($this->app->make(BaseComptes::class), config()->string('ntanova.comptes.cle')));
        $this->app->bind(ConnexionGoogle::class, ComptesLaravel::class);
        $this->app->bind(InvitationsRecues::class, fn () => new InvitationsPostgres($this->app->make(BaseComptes::class)));
        $this->app->bind(HorairesProposes::class, fn () => new HorairesPostgres($this->app->make(BaseComptes::class)));

        $this->app->singleton(Authentification::class, fn () => match (config()->string('ntanova.comptes.pilote')) {
            'laravel' => $this->app->make(ComptesLaravel::class),
            'supabase' => new AuthSupabase(
                config()->string('ntanova.donnees.url'),
                config()->string('ntanova.donnees.cle_publique'),
                $this->app->make(DataApi::class),
            ),
            default => throw new InvalidArgumentException('Pilote de comptes inconnu.'),
        });
        $this->app->bind(RelectureDesAcces::class, fn () => config('ntanova.comptes.pilote') === 'laravel' ? $this->app->make(ComptesLaravel::class) : new AccesParLaBase($this->app->make(DataApi::class)));
        // L'identité du métier de la personne connectée, pour un contrôleur qui la demande : celle que le garde a confirmée
        // pour cette requête (aucun appel de plus), ou un visiteur renvoyé vers la connexion.
        $this->app->bind(Identite::class, function (Application $app): Identite {
            $personne = $app->make('auth')->guard()->user();

            return $personne instanceof PersonneConnectee ? $personne->identite : throw new AuthenticationException;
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

    /**
     * Les fonctions de la base ne s'appellent que sur cette machine pendant la migration (autorisation du fondateur du
     * 18/12/2026 : pile éphémère locale et données fictives). Une base partagée demandera une décision distincte.
     */
    private static function dataApiLocale(): DataApi
    {
        $url = config()->string('ntanova.donnees.url');
        $hote = parse_url($url, PHP_URL_HOST);
        if (parse_url($url, PHP_URL_SCHEME) !== 'http' || ! in_array($hote, ['127.0.0.1', 'localhost', '[::1]'], true)) {
            throw new RuntimeException("La Data API n’est appelée que sur la pile locale pendant la migration ({$url} refusé).");
        }

        return new DataApi($url, config()->string('ntanova.donnees.cle_publique'));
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

        // Le même garde Laravel quel que soit le fournisseur choisi.
        Auth::extend('ntanova', fn (Application $app) => new GardeDeSession(
            $app->make(Authentification::class),
            fn (): Request => $app->make('request'),
            config('ntanova.comptes.pilote') === 'laravel' ? 0 : config()->integer('ntanova.session.marge_de_renouvellement'),
        ));

        View::composer('components.layouts.public', GabaritPublic::class);

        // Limiter la récupération par adresse et par machine, même si le compte est inconnu.
        RateLimiter::for('recuperation', fn (Request $r) => [
            Limit::perMinute(10)->by('ip|'.$r->ip()),
            Limit::perMinute(5)->by('adresse|'.hash('sha256', mb_strtolower($r->string('courriel')->trim()->value()))),
        ]);
        RateLimiter::for('connexion', fn (Request $request) => Limit::perMinute(5)->by(
            $request->routeIs('connexion.code.store')
                ? 'code|'.(config('ntanova.comptes.pilote') === 'laravel' ? Auth::id() : $request->session()->getId())
                : 'mot-de-passe|'.mb_strtolower($request->string('courriel')->trim()->value()).'|'.$request->ip(),
        ));
    }
}
