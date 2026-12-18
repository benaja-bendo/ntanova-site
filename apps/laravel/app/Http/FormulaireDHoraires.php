<?php

declare(strict_types=1);

namespace App\Http;

use App\Metier\Acces\HorairesDUnSite;
use App\Metier\Acces\Identite;
use App\Metier\Acces\PropositionDHoraires;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Str;

/**
 * Ce que les formulaires d'horaires gardent entre l'affichage et le POST, chiffré et authentifié par la clé de
 * l'application, lié à son action, au compte et au site : le navigateur ne peut ni le lire utilement ni le substituer.
 * L'envoi garde la base exacte lue et l'identifiant d'envoi tiré au chargement ; le retrait, l'identifiant exact de la
 * proposition et la version affichée ; la réponse, les mêmes et l'identifiant de réponse tiré au chargement. Au POST, rien
 * n'est relu à neuf : la base compare.
 */
final readonly class FormulaireDHoraires
{
    private const string ENVOI = 'envoi';

    private const string RETRAIT = 'retrait';

    private const string REPONSE = 'reponse';

    public function __construct(private Encrypter $chiffre) {}

    public function emettre(Identite $personne, HorairesDUnSite $page): string
    {
        return $this->sceller(self::ENVOI, $personne, $page->site, ['envoi' => Str::uuid()->toString(), 'base' => $page->base]);
    }

    /** @return array{envoi: string, base: array<string, mixed>}|null Null : jeton altéré, d'une autre action, d'un autre compte ou site. */
    public function lire(string $jeton, Identite $personne, string $site): ?array
    {
        $donnees = $this->ouvrir($jeton, self::ENVOI, $personne, $site);
        if ($donnees === null || ! is_string($donnees['envoi'] ?? null) || ! Str::isUuid($donnees['envoi']) || ! is_array($donnees['base'] ?? null)) {
            return null;
        }
        /** @var array<string, mixed> $base */
        $base = $donnees['base'];

        return ['envoi' => $donnees['envoi'], 'base' => $base];
    }

    public function emettreRetrait(Identite $personne, string $site, PropositionDHoraires $proposition): string
    {
        return $this->sceller(self::RETRAIT, $personne, $site, ['proposition' => $proposition->id, 'version' => $proposition->version]);
    }

    /** La version affichée, ou null : jeton altéré, d'une autre action, d'un autre compte, site ou proposition. */
    public function lireRetrait(string $jeton, Identite $personne, string $site, string $proposition): ?int
    {
        $donnees = $this->ouvrir($jeton, self::RETRAIT, $personne, $site);
        if ($donnees === null || ($donnees['proposition'] ?? null) !== $proposition || ! is_int($donnees['version'] ?? null)) {
            return null;
        }

        return $donnees['version'];
    }

    /**
     * La réponse à la question affichée : l'identifiant exact de la proposition, la version lue et l'identifiant de
     * réponse tiré ici, le même pour tous les envois de ce formulaire (double appui, réponse perdue).
     */
    public function emettreReponse(Identite $personne, string $site, PropositionDHoraires $proposition): string
    {
        return $this->sceller(self::REPONSE, $personne, $site, ['proposition' => $proposition->id, 'version' => $proposition->version, 'reponse' => Str::uuid()->toString()]);
    }

    /** @return array{version: int, reponse: string}|null Null : jeton altéré, d'une autre action, d'un autre compte, site ou proposition. */
    public function lireReponse(string $jeton, Identite $personne, string $site, string $proposition): ?array
    {
        $donnees = $this->ouvrir($jeton, self::REPONSE, $personne, $site);
        if ($donnees === null || ($donnees['proposition'] ?? null) !== $proposition || ! is_int($donnees['version'] ?? null)
            || ! is_string($donnees['reponse'] ?? null) || ! Str::isUuid($donnees['reponse'])) {
            return null;
        }

        return ['version' => $donnees['version'], 'reponse' => $donnees['reponse']];
    }

    /** @param  array<string, mixed>  $donnees */
    private function sceller(string $action, Identite $personne, string $site, array $donnees): string
    {
        return $this->chiffre->encryptString(json_encode(
            ['action' => $action, 'compte' => $personne->compte, 'site' => $site] + $donnees, JSON_THROW_ON_ERROR,
        ));
    }

    /** @return array<mixed>|null */
    private function ouvrir(string $jeton, string $action, Identite $personne, string $site): ?array
    {
        try {
            $donnees = json_decode($this->chiffre->decryptString($jeton), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
        if (! is_array($donnees) || ($donnees['action'] ?? null) !== $action || ($donnees['compte'] ?? null) !== $personne->compte
            || ($donnees['site'] ?? null) !== $site) {
            return null;
        }

        return $donnees;
    }
}
