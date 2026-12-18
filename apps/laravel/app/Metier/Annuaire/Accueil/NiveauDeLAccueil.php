<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Un cycle de « Par niveau », qui a au moins une école : sa lettre ouvre la liste filtrée. */
final readonly class NiveauDeLAccueil
{
    public function __construct(
        public string $lettre,
        public string $mot,
    ) {}
}
