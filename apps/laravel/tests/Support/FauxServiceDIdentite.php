<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Un faux Supabase Auth (et la lecture du profil par la Data API), pour les essais de connexion sans pile : chaque jeton
 * porte le compte (`sub`), et Auth répond pour ce compte-là, comme le vrai. Les mêmes parcours contre la vraie pile :
 * ConnexionParSupabaseTest et SessionsSurServeurTest.
 */
final class FauxServiceDIdentite
{
    public const string AUTH = 'http://127.0.0.1:56421';

    public const string ROSE = 'c7000000-0000-4000-8000-0000000000a3';

    public const string PAUL = 'c7000000-0000-4000-8000-0000000000a4';

    private const array NOMS = [self::ROSE => 'Rose [Exemple]', self::PAUL => 'Paul [Exemple]'];

    /** Un jeton au format JWT (signature factice : seul Auth la vérifie, ici simulé). */
    public static function jeton(string $aal = 'aal1', string $marque = 'a', string $compte = self::ROSE): string
    {
        $partie = fn (array $donnees) => rtrim(strtr(base64_encode((string) json_encode($donnees)), '+/', '-_'), '=');

        return $partie(['alg' => 'ES256']).'.'.$partie(['sub' => $compte, 'aal' => $aal, 'marque' => $marque]).'.signature-'.$marque;
    }

    /** @return array{access_token: string, refresh_token: string, expires_at: int} */
    public static function reponseDeSession(string $aal = 'aal1', string $marque = 'a', int $dans = 3600, string $compte = self::ROSE): array
    {
        return [
            'access_token' => self::jeton($aal, $marque, $compte),
            'refresh_token' => "renouvellement-{$marque}",
            'expires_at' => time() + $dans,
        ];
    }

    /** @return array{personne: array{acces: string, renouvellement: string, expire_a: int}} */
    public static function sessionOuverte(string $aal = 'aal1', string $marque = 'a', int $dans = 3600, string $compte = self::ROSE): array
    {
        $s = self::reponseDeSession($aal, $marque, $dans, $compte);

        return ['personne' => ['acces' => $s['access_token'], 'renouvellement' => $s['refresh_token'], 'expire_a' => $s['expires_at']]];
    }

    /**
     * @param  list<array<string, string>>|null  $profils  null : le profil du compte du jeton ; [] : aucun profil
     * @param  list<array<string, string>>  $facteurs
     * @param  array<string, mixed>  $plus  d'autres réponses (adresse => réponse), prioritaires
     */
    public static function installer(int $statutUtilisateur = 200, ?array $profils = null, array $facteurs = [], array $plus = []): void
    {
        $a = self::AUTH;
        Http::fake($plus + [
            "{$a}/auth/v1/token?grant_type=password" => fn (Request $r) => $r['password'] === 'bon-mot-de-passe'
                ? Http::response(self::reponseDeSession())
                : Http::response(['error_code' => 'invalid_credentials'], 400),
            "{$a}/auth/v1/token?grant_type=refresh_token" => fn (Request $r) => $r['refresh_token'] === 'renouvellement-a'
                ? Http::response(self::reponseDeSession(marque: 'b'))
                : Http::response(['error_code' => 'refresh_token_not_found'], 400),
            "{$a}/auth/v1/user" => fn (Request $r) => $statutUtilisateur === 200
                ? Http::response(['id' => self::compteDuJeton($r), 'email' => 'personne@recette.invalid', 'factors' => $facteurs])
                : Http::response(['error_code' => 'session_not_found'], $statutUtilisateur),
            "{$a}/auth/v1/factors/facteur-1/challenge" => Http::response(['id' => 'defi-1']),
            "{$a}/auth/v1/factors/facteur-1/verify" => fn (Request $r) => $r['code'] === '123456'
                ? Http::response(self::reponseDeSession('aal2', 'c'))
                : Http::response(['error_code' => 'mfa_verification_failed'], 422),
            "{$a}/auth/v1/logout?scope=local" => Http::response(null, 204),
            "{$a}/rest/v1/profiles*" => fn (Request $r) => Http::response($profils ?? [
                ['id' => self::compteDuJeton($r), 'display_name' => self::NOMS[self::compteDuJeton($r)] ?? 'Sans nom'],
            ]),
        ]);
    }

    /** Le compte que porte le jeton de la requête (`sub`), lu comme Auth le ferait après vérification. */
    private static function compteDuJeton(Request $r): string
    {
        $jeton = substr($r->header('Authorization')[0] ?? '', 7);
        $charge = json_decode((string) base64_decode(strtr(explode('.', $jeton)[1] ?? '', '-_', '+/')), true);

        return is_array($charge) && is_string($charge['sub'] ?? null) ? $charge['sub'] : '';
    }
}
