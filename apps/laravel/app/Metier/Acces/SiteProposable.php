<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Un site où la personne peut proposer une correction, d'après ses mandats actifs (`my_proposable_sites`). */
final readonly class SiteProposable
{
    public function __construct(
        public string $site,
        public string $ecole,
        public string $nom,
        public bool $publie,
    ) {}
}
