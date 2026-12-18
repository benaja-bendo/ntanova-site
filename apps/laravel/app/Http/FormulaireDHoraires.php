<?php

declare(strict_types=1);

namespace App\Http;

use App\Metier\Acces\HorairesDUnSite;
use App\Metier\Acces\Identite;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Str;

/**
 * Ce que le formulaire d'horaires garde entre l'affichage et l'envoi : la base exacte lue au chargement et l'identifiant
 * d'envoi tiré à ce moment, liés au compte et au site. Chiffrés et authentifiés par la clé de l'application : le
 * navigateur ne peut ni les lire utilement ni les substituer. Au POST, la base n'est jamais relue à neuf.
 */
final readonly class FormulaireDHoraires
{
    public function __construct(private Encrypter $chiffre) {}

    public function emettre(Identite $personne, HorairesDUnSite $page): string
    {
        return $this->chiffre->encryptString(json_encode([
            'compte' => $personne->compte,
            'site' => $page->site,
            'envoi' => Str::uuid()->toString(),
            'base' => $page->base,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{envoi: string, base: array<string, mixed>}|null Null : jeton altéré, d'un autre compte ou d'un autre site. */
    public function lire(string $jeton, Identite $personne, string $site): ?array
    {
        try {
            $donnees = json_decode($this->chiffre->decryptString($jeton), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
        if (! is_array($donnees) || ($donnees['compte'] ?? null) !== $personne->compte || ($donnees['site'] ?? null) !== $site
            || ! is_string($donnees['envoi'] ?? null) || ! Str::isUuid($donnees['envoi']) || ! is_array($donnees['base'] ?? null)) {
            return null;
        }
        /** @var array<string, mixed> $base */
        $base = $donnees['base'];

        return ['envoi' => $donnees['envoi'], 'base' => $base];
    }
}
