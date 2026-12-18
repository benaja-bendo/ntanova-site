<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\Supabase\DataApi;
use App\Infrastructure\Supabase\ErreurDeLaBase;
use App\Metier\Acces\JetonDAcces;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * La pile éphémère locale gardée par `node outils/recette/donnees-laravel.mjs --garder`, vue par les tests.
 *
 * Les essais qui l'utilisent ne tournent qu'avec le jeton de cette recette (`NTANOVA_RECETTE_JETON`, affiché par le
 * script) : sans lui, ils sont sautés. Les clés locales sont relues à chaque passage par `pile-ephemere.sh etat`.
 * Les comptes sont ceux des données fictives (`@recette.invalid`) : leurs mots de passe et le secret TOTP d'Ada se
 * lisent dans `identifiants-recette.json`, que le script écrit dans le dossier de la pile ; les essais ne les changent
 * pas, pour ne pas défaire une recette à la main menée en même temps.
 */
final class PileJetable
{
    public const array COMPTES = [
        'ada' => 'c7000000-0000-4000-8000-0000000000a1',
        'remi' => 'c7000000-0000-4000-8000-0000000000a2',
        'rose' => 'c7000000-0000-4000-8000-0000000000a3',
        'paul' => 'c7000000-0000-4000-8000-0000000000a4',
        'theo' => 'c7000000-0000-4000-8000-0000000000a5',
        'nina' => 'c7000000-0000-4000-8000-0000000000a6',
    ];

    /** Les identifiants de recette de la pile (outils/recette/recette-commun.mjs), effacés avec elle. */
    private const string IDENTIFIANTS = '/tmp/ntanova-recette-source/identifiants-recette.json';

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

    /** @var array<string, array<string, string>>|null */
    private static ?array $identifiants = null;

    /** Le mot de passe d'une personne des données fictives, tiré par le script pour cette pile. */
    public static function motDePasseDe(string $personne): string
    {
        return self::identifiantsDe($personne)['motDePasse'] ?? throw new RuntimeException("Pas de mot de passe pour {$personne}.");
    }

    /** Le secret TOTP (base32) du facteur de tous les jours d'une personne des données fictives (Ada). */
    public static function secretTotpDe(string $personne): string
    {
        return self::identifiantsDe($personne)['totp'] ?? throw new RuntimeException("Pas de second facteur pour {$personne}.");
    }

    /** @return array<string, string> */
    private static function identifiantsDe(string $personne): array
    {
        if (self::$identifiants === null) {
            /** @var array{jeton: string, comptes: list<array<string, string>>} $fichier */
            $fichier = json_decode((string) file_get_contents(self::IDENTIFIANTS), true, flags: JSON_THROW_ON_ERROR);
            if ($fichier['jeton'] !== (string) env('NTANOVA_RECETTE_JETON')) {
                throw new RuntimeException('Ces identifiants ne sont pas ceux de la pile de ce jeton.');
            }
            self::$identifiants = array_column($fichier['comptes'], null, 'cle');
        }

        return self::$identifiants[$personne] ?? throw new RuntimeException("{$personne} n’est pas une personne des données fictives.");
    }

    /** Le jeton d'accès d'une personne des données fictives, par la connexion de Supabase Auth. */
    public static function jetonDe(string $personne): JetonDAcces
    {
        if (! isset(self::$jetons[$personne])) {
            $jeton = self::connexion("{$personne}@recette.invalid", self::motDePasseDe($personne))['access_token'];
            self::$jetons[$personne] = is_string($jeton) ? $jeton : throw new RuntimeException("Connexion de {$personne} impossible.");
        }

        return new JetonDAcces(self::$jetons[$personne]);
    }

    /**
     * Un compte jetable (adresse confirmée, profil donné par le déclencheur), pour les essais qui le déconnectent, le
     * suppriment ou lui ajoutent un second facteur sans toucher aux données fictives partagées.
     *
     * @return array{id: string, courriel: string, motDePasse: string}
     */
    public static function compteJetable(): array
    {
        $courriel = 'essai-'.Str::lower(Str::random(12)).'@recette.invalid';
        $motDePasse = 'essai-'.Str::uuid()->toString();
        $id = self::admin()->post('/admin/users', ['email' => $courriel, 'password' => $motDePasse, 'email_confirm' => true])->throw()->json('id');

        return ['id' => is_string($id) ? $id : throw new RuntimeException('Compte jetable non créé.'), 'courriel' => $courriel, 'motDePasse' => $motDePasse];
    }

    public static function supprimerCompte(string $id): void
    {
        self::admin()->delete("/admin/users/{$id}");
    }

    /** Une requête SQL sur la pile, par son script (superutilisateur local) : pour casser exprès une donnée d'essai. */
    public static function sql(string $requete): string
    {
        $script = dirname(base_path(), 2).'/outils/recette/pile-ephemere.sh';

        return Process::env(['NTANOVA_RECETTE_JETON' => (string) env('NTANOVA_RECETTE_JETON')])
            ->run([$script, 'psql', 'source', '-Atc', $requete])
            ->throw()
            ->output();
    }

    /** @return array<string, mixed> */
    public static function connexion(string $courriel, string $motDePasse): array
    {
        $etat = self::etat();

        /** @var array<string, mixed> */
        return Http::withHeaders(['apikey' => $etat['PUBLISHABLE_KEY']])
            ->post("{$etat['API_URL']}/auth/v1/token?grant_type=password", ['email' => $courriel, 'password' => $motDePasse])
            ->throw()
            ->json();
    }

    /** Un second facteur TOTP activé pour ce compte ; rend son secret (base32). */
    public static function activerUnSecondFacteur(string $jeton): string
    {
        $etat = self::etat();
        $auth = Http::baseUrl("{$etat['API_URL']}/auth/v1")->withToken($jeton)->withHeaders(['apikey' => $etat['PUBLISHABLE_KEY']]);
        $facteur = $auth->post('/factors', ['factor_type' => 'totp', 'friendly_name' => 'essai'])->throw();
        $id = (string) $facteur->json('id');
        $secret = (string) $facteur->json('totp.secret');
        $defi = (string) $auth->post("/factors/{$id}/challenge")->throw()->json('id');
        $auth->post("/factors/{$id}/verify", ['challenge_id' => $defi, 'code' => self::codeTotp($secret)])->throw();

        return $secret;
    }

    /** Le code TOTP du moment (RFC 6238 : SHA-1, 30 s, six chiffres), comme une application d'authentification. */
    public static function codeTotp(string $secret, int $decalage = 0): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split(rtrim(strtoupper($secret), '=')) as $lettre) {
            $bits .= str_pad(decbin((int) strpos($alphabet, $lettre)), 5, '0', STR_PAD_LEFT);
        }
        $cle = implode('', array_map(fn (string $octet) => chr((int) bindec($octet)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
        $empreinte = hash_hmac('sha1', pack('J', intdiv(time(), 30) + $decalage), $cle, true);
        $position = ord($empreinte[19]) & 0x0F;
        $nombre = (unpack('N', substr($empreinte, $position, 4))[1] ?? 0) & 0x7FFFFFFF;

        return str_pad((string) ($nombre % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    private static function admin(): PendingRequest
    {
        $etat = self::etat();

        return Http::baseUrl("{$etat['API_URL']}/auth/v1")->withToken($etat['SECRET_KEY'])->withHeaders(['apikey' => $etat['SECRET_KEY']]);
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
