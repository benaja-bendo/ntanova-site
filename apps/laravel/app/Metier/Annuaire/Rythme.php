<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Les rythmes des formations d'un campus (study_rhythm dans src/modele/listes.ts). */
enum Rythme: string
{
    case Jour = 'jour';
    case Soir = 'soir';
    case Weekend = 'weekend';
}
