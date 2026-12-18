<?php

declare(strict_types=1);

namespace App\Infrastructure\Supabase;

use App\Metier\Acces\Authentification;
use App\Metier\Acces\CodeRefuse;
use App\Metier\Acces\IdentifiantsRefuses;
use App\Metier\Acces\Identite;
use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\NiveauDAuthentification;
use App\Metier\Acces\ProfilAbsent;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use App\Metier\Acces\SessionFermee;
use App\Metier\Acces\SessionOuverte;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Supabase Auth, appelé par le serveur : les comptes restent chez lui pendant la coexistence (aucune table de comptes
 * Laravel). Les jetons ne quittent pas le serveur : la session Laravel les garde, chiffrée, derrière un cookie HttpOnly.
 *
 * Vérifier le jeton localement (clé publique ES256) ne suffit pas : une session déconnectée ou un compte supprimé y
 * restent valides jusqu'à une heure (essai du lot 10). `identifier()` demande donc à Auth, à chaque requête privée, si
 * la session vit encore (`GET /auth/v1/user`), puis relit le profil par la Data API.
 * Documentation : https://supabase.com/docs/guides/auth/jwts, https://supabase.com/docs/guides/auth/sessions.
 */
final readonly class AuthSupabase implements Authentification
{
    public function __construct(
        private string $url,
        #[\SensitiveParameter] private string $clePublique,
        private DataApi $donnees,
        private int $delai = 5,
    ) {}

    public function connecter(string $courriel, #[\SensitiveParameter] string $motDePasse): SessionOuverte
    {
        $reponse = $this->envoyer(fn () => $this->requete()->post('/token?grant_type=password', [
            'email' => $courriel,
            'password' => $motDePasse,
        ]));
        if ($reponse->status() === 429) {
            throw new IdentifiantsRefuses('Trop de tentatives : réessayez dans quelques minutes.');
        }
        if ($reponse->clientError()) {
            throw new IdentifiantsRefuses;
        }

        return self::session(self::exigerUnSucces($reponse));
    }

    public function renouveler(#[\SensitiveParameter] string $renouvellement): SessionOuverte
    {
        $reponse = $this->envoyer(fn () => $this->requete()->post('/token?grant_type=refresh_token', [
            'refresh_token' => $renouvellement,
        ]));
        if ($reponse->clientError()) {
            throw new SessionFermee;
        }

        return self::session(self::exigerUnSucces($reponse));
    }

    public function identifier(JetonDAcces $jeton): Identite
    {
        $reponse = $this->envoyer(fn () => $this->requete($jeton)->get('/user'));
        if ($reponse->clientError()) {
            throw new SessionFermee;
        }
        $compte = self::exigerUnSucces($reponse)->json();
        if (! is_array($compte) || ! is_string($compte['id'] ?? null)) {
            throw new SessionFermee;
        }

        try {
            $profil = $this->donnees->lire('profiles', ['id', 'display_name'], ['id' => $compte['id']], $jeton)[0] ?? null;
        } catch (ErreurDeLaBase $e) {
            throw $e->estUnRefus() ? new SessionFermee : new ServiceDIdentiteIndisponible;
        }
        if ($profil === null) {
            throw new ProfilAbsent;
        }

        $facteurs = is_array($compte['factors'] ?? null) ? $compte['factors'] : [];

        return new Identite(
            compte: $compte['id'],
            courriel: is_string($compte['email'] ?? null) ? $compte['email'] : '',
            nom: is_string($profil['display_name'] ?? null) ? $profil['display_name'] : '',
            niveau: NiveauDAuthentification::duJeton(self::revendication($jeton, 'aal')),
            secondsFacteurs: self::facteursVerifies($facteurs),
            jeton: $jeton,
        );
    }

    public function verifierLeCode(Identite $identite, string $facteur, string $code): SessionOuverte
    {
        // Les facteurs viennent de l'identité que Auth a confirmée pour cette requête : pas de second `GET /user`.
        if (! array_key_exists($facteur, $identite->secondsFacteurs)) {
            throw new CodeRefuse($identite->aUnSecondFacteur() ? 'Cet appareil n’est pas l’un des vôtres.' : 'Aucun second facteur n’est activé sur ce compte.');
        }
        $jeton = $identite->jeton;

        $defi = $this->envoyer(fn () => $this->requete($jeton)->post("/factors/{$facteur}/challenge"));
        if ($defi->status() === 401 || $defi->status() === 403) {
            throw new SessionFermee;
        }
        $idDuDefi = self::exigerUnSucces($defi)->json('id');
        $reponse = $this->envoyer(fn () => $this->requete($jeton)->post("/factors/{$facteur}/verify", [
            'challenge_id' => $idDuDefi,
            'code' => $code,
        ]));
        if ($reponse->clientError()) {
            throw new CodeRefuse;
        }

        return self::session(self::exigerUnSucces($reponse));
    }

    public function deconnecter(JetonDAcces $jeton): void
    {
        try {
            $this->requete($jeton)->post('/logout?scope=local');
        } catch (ConnectionException) {
            // La session Laravel est fermée de toute façon ; le jeton d'accès expirera seul.
        }
    }

    private function requete(?JetonDAcces $jeton = null): PendingRequest
    {
        return Http::baseUrl(rtrim($this->url, '/').'/auth/v1')
            ->timeout($this->delai)
            ->acceptJson()
            ->withHeaders(['apikey' => $this->clePublique])
            ->withToken($jeton?->valeur() ?? $this->clePublique);
    }

    /** @param  callable(): Response  $appel */
    private function envoyer(callable $appel): Response
    {
        try {
            return $appel();
        } catch (ConnectionException) {
            throw new ServiceDIdentiteIndisponible;
        }
    }

    private static function exigerUnSucces(Response $reponse): Response
    {
        return $reponse->successful() ? $reponse : throw new ServiceDIdentiteIndisponible;
    }

    private static function session(Response $reponse): SessionOuverte
    {
        $acces = $reponse->json('access_token');
        $renouvellement = $reponse->json('refresh_token');
        $expireA = $reponse->json('expires_at');
        if (! is_string($acces) || ! is_string($renouvellement) || ! is_int($expireA)) {
            throw new ServiceDIdentiteIndisponible;
        }

        return new SessionOuverte(new JetonDAcces($acces), $renouvellement, $expireA);
    }

    /**
     * Les facteurs TOTP vérifiés, identifiant => nom, triés par nom : Auth ne les rend pas toujours dans le même ordre.
     *
     * @param  array<mixed>  $facteurs
     * @return array<string, string>
     */
    private static function facteursVerifies(array $facteurs): array
    {
        $verifies = [];
        foreach ($facteurs as $f) {
            if (is_array($f) && ($f['factor_type'] ?? null) === 'totp' && ($f['status'] ?? null) === 'verified'
                && is_string($f['id'] ?? null) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $f['id']) === 1) {
                $verifies[$f['id']] = is_string($f['friendly_name'] ?? null) && $f['friendly_name'] !== '' ? $f['friendly_name'] : 'Appareil sans nom';
            }
        }
        asort($verifies);

        return $verifies;
    }

    /**
     * Une revendication du jeton, lue sans vérifier sa signature : Auth vient de confirmer ce même jeton (`/user`).
     * Jamais une source de droits : seulement le niveau d'assurance, que la base relit elle-même.
     */
    private static function revendication(JetonDAcces $jeton, string $cle): ?string
    {
        $parties = explode('.', $jeton->valeur());
        $charge = json_decode((string) base64_decode(strtr($parties[1] ?? '', '-_', '+/'), true), true);
        $valeur = is_array($charge) ? ($charge[$cle] ?? null) : null;

        return is_string($valeur) ? $valeur : null;
    }
}
