<?php

namespace App\Enums;

/**
 * La façon dont NTanova a vérifié la désignation d'un directeur auprès de l'école.
 */
enum CanalVerification: string
{
    case Appel = 'appel';
    case SurPlace = 'sur_place';
    case Ecrit = 'ecrit';
    case Autre = 'autre';

    public function libelle(): string
    {
        return match ($this) {
            self::Appel => 'Appel téléphonique',
            self::SurPlace => 'Visite sur place',
            self::Ecrit => 'Écrit de l’école',
            self::Autre => 'Autre',
        };
    }
}
