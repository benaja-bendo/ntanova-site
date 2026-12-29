<?php

namespace App\Enums;

enum ModePublication: string
{
    case Direct = 'direct';
    case Relecture = 'relecture';

    public function libelle(): string
    {
        return match ($this) {
            self::Direct => 'Mise à jour directe',
            self::Relecture => 'Relecture par NTanova',
        };
    }

    public function detail(): string
    {
        return match ($this) {
            self::Direct => 'Les modifications de l’école paraissent immédiatement sur la page publique.',
            self::Relecture => 'Chaque modification de l’école attend une validation de NTanova avant de paraître.',
        };
    }
}
