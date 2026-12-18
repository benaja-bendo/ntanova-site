<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Retirer une proposition d'horaires précise, d'un site précis, à la version que la personne a lue. */
final readonly class RetraitDHoraires
{
    public function __construct(
        public string $site,
        public string $proposition,
        public int $version,
    ) {}
}
