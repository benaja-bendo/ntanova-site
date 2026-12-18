<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\Supabase\DataApi;
use App\Infrastructure\Supabase\ErreurDeLaBase;
use App\Metier\Acces\JetonDAcces;
use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * La pile éphémère locale gardée par `node outils/recette/donnees-laravel.mjs --garder`, vue par les tests.
 *
 * Les essais qui l'utilisent ne tournent qu'avec le jeton de cette recette (`NTANOVA_RECETTE_JETON`, affiché par le
 * script) : sans lui, ils sont sautés. Les clés locales sont relues à chaque passage par `pile-ephemere.sh etat`,
 * jamais écrites dans un fichier. Les comptes sont ceux des données fictives (`@recette.invalid`) : le test leur
 * donne un mot de passe tiré au hasard, le temps de la connexion.
 */
final class PileJetable
{
    public const array COMPTES = [
        'ada' => 'c7000000-0000-4000-8000-0000000000a1',
        'remi' => 'c7000000-0000-4000-8000-0000000000a2',
        'rose' => 'c7000000-0000-4000-8000-0000000000a3',
    ];

    public const array SITES = [
        'palmiers' => 'b7000000-0000-4000-8000-000000000011',
        'centre' => 'b7000000-0000-4000-8000-000000000021',
        'mpita' => 'b7000000-0000-4000-8000-000000000022',
        'quartier' => 'b7000000-0000-4000-8000-000000000031',
        'brouillon' => 'b7000000-0000-4000-8000-000000000033',
    ];

    public const array ECOLES = [
        'palmiers' => 'a7000000-0000-4000-8000-000000000001',
        'manguiers' => 'a7000000-0000-4000-8000-000000000002',
    ];

    /** @var array<string, string>|null */
    private static ?array $etat = null;

    /** @var array<string, string> */
    private static array $jetons = [];

    public static function disponible(): bool
    {
        return (string) env('NTANOVA_RECETTE_JETON', '') !== '';
    }

    /** @return array<string, string> */
    public static function etat(): array
    {
        if (self::$etat !== null) {
            return self::$etat;
        }
        $script = dirname(base_path(), 2).'/outils/recette/pile-ephemere.sh';
        $sortie = Process::env(['NTANOVA_RECETTE_JETON' => (string) env('NTANOVA_RECETTE_JETON')])
            ->run([$script, 'etat', 'source'])
            ->throw()
            ->output();
        /** @var array<string, string> $etat */
        $etat = json_decode($sortie, true, flags: JSON_THROW_ON_ERROR);
        if (! str_starts_with($etat['API_URL'] ?? '', 'http://127.0.0.1:564')) {
            throw new RuntimeException('Ce n’est pas la pile éphémère locale : arrêt avant tout appel.');
        }

        return self::$etat = $etat;
    }

    /** Laravel vers cette pile : la Data API et ses seules adresses ouvertes aux appels réels. */
    public static function brancher(): void
    {
        $etat = self::etat();
        config([
            'ntanova.donnees.url' => $etat['API_URL'],
            'ntanova.donnees.cle_publique' => $etat['PUBLISHABLE_KEY'],
        ]);
        Http::allowStrayRequests([$etat['API_URL'].'/*']);
    }

    /** Le jeton d'accès d'une personne des données fictives, par la connexion de Supabase Auth. */
    public static function jetonDe(string $personne): JetonDAcces
    {
        if (! isset(self::$jetons[$personne])) {
            $etat = self::etat();
            $motDePasse = 'essai-'.Str::uuid()->toString();
            Http::withToken($etat['SECRET_KEY'])->withHeaders(['apikey' => $etat['SECRET_KEY']])
                ->put("{$etat['API_URL']}/auth/v1/admin/users/".self::COMPTES[$personne], ['password' => $motDePasse])
                ->throw();
            $jeton = Http::withHeaders(['apikey' => $etat['PUBLISHABLE_KEY']])
                ->post("{$etat['API_URL']}/auth/v1/token?grant_type=password", [
                    'email' => "{$personne}@recette.invalid",
                    'password' => $motDePasse,
                ])
                ->throw()
                ->json('access_token');
            self::$jetons[$personne] = is_string($jeton) ? $jeton : throw new RuntimeException("Connexion de {$personne} impossible.");
        }

        return new JetonDAcces(self::$jetons[$personne]);
    }

    /**
     * Une proposition envoyée depuis un autre processus PHP (`Concurrency`), pour mettre deux envois face à face. La
     * fonction rend « écrit » ou le code SQL du refus. Elle vit ici : un processus fils ne recharge pas une classe de Pest.
     *
     * @param  array<string, string>  $etat
     * @param  array<string, mixed>  $parametres
     */
    public static function envoiDansUnAutreProcessus(array $etat, string $jeton, array $parametres): Closure
    {
        return static function () use ($etat, $jeton, $parametres): string {
            try {
                (new DataApi($etat['API_URL'], $etat['PUBLISHABLE_KEY']))
                    ->appeler('submit_page_proposal', $parametres, new JetonDAcces($jeton));

                return 'écrit';
            } catch (ErreurDeLaBase $e) {
                return $e->codeSql;
            }
        };
    }
}
