<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Le niveau d'assurance de la session (`aal` du jeton) : un mot de passe seul, ou un second facteur vérifié. */
enum NiveauDAuthentification: string
{
    case MotDePasse = 'aal1';
    case DeuxFacteurs = 'aal2';

    public static function duJeton(?string $aal): self
    {
        return self::tryFrom((string) $aal) ?? self::MotDePasse;
    }

    public function libelle(): string
    {
        return match ($this) {
            self::MotDePasse => 'Mot de passe',
            self::DeuxFacteurs => 'Mot de passe et code à usage unique',
        };
    }
}
