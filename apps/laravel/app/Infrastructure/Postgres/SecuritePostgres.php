<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Acces\Identite;
use App\Metier\Acces\SecuriteDuCompte;
use Illuminate\Support\Facades\Hash;

final readonly class SecuritePostgres implements SecuriteDuCompte
{
    public function __construct(private BaseComptes $base, #[\SensitiveParameter] private string $cle) {}

    public function demanderCode(string $courriel, #[\SensitiveParameter] string $code): bool
    {
        return ($this->base->ligne('select identite.demander_code(?,?) as ok', [$courriel, hash('sha256', $code)])['ok'] ?? false) === true;
    }

    public function changerMotDePasse(string $courriel, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $motDePasse): bool
    {
        return ($this->base->ligne('select identite.changer_mot_de_passe(?,?,?) as ok', [$courriel, hash('sha256', $code), Hash::make($motDePasse)])['ok'] ?? false) === true;
    }

    public function modifierAppareil(Identite $personne, ?string $ancien, ?string $nom, #[\SensitiveParameter] ?string $secret, ?int $pas): bool
    {
        return ($this->base->ligne('select identite.modifier_appareil(?,?,?,?,?,?) as ok', [hash('sha256', $personne->jeton->valeur()), $ancien, $nom, $secret, $pas, $this->cle])['ok'] ?? false) === true;
    }
}
