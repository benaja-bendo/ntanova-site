<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Une case de la trame où au moins une école publiée est située, plus grosse avec plus d'écoles. */
final readonly class PointJaune
{
    public function __construct(
        public float $x,
        public float $y,
        public float $r,
    ) {}
}
