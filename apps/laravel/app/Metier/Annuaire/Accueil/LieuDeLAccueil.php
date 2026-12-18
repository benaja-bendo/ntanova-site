<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Un arrondissement qui a au moins une fiche publiée. */
final readonly class LieuDeLAccueil
{
    public function __construct(
        public string $nom,
        public string $slug,
        public int $total,
    ) {}
}
