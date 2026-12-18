<?php

declare(strict_types=1);

namespace App\Metier\Acces;

interface SecuriteDuCompte
{
    public function demanderCode(string $courriel, #[\SensitiveParameter] string $code): bool;

    public function changerMotDePasse(string $courriel, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $motDePasse): bool;

    public function modifierAppareil(Identite $personne, ?string $ancien, ?string $nom, #[\SensitiveParameter] ?string $secret, ?int $pas): bool;
}
