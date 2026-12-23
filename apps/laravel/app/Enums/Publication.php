<?php

namespace App\Enums;

enum Publication: string
{
    case Brouillon = 'brouillon';
    case Publiee = 'publiee';
    case Retiree = 'retiree';

    public function libelle(): string
    {
        return match ($this) {
            self::Brouillon => 'brouillon',
            self::Publiee => 'publiée',
            self::Retiree => 'retirée',
        };
    }
}
