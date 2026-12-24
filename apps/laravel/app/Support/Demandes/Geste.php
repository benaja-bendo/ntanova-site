<?php

namespace App\Support\Demandes;

/** La suite normale d'une demande : un bouton, son adresse, et ce qu'il envoie sans le montrer. */
final readonly class Geste
{
    /** @param array<string, string|int> $champs */
    public function __construct(
        public string $libelle,
        public string $adresse,
        public array $champs = [],
        public ?string $annonce = null,
        public ?string $ancre = null,
        public bool $lien = false,
        public bool $retrait = false,
    ) {}
}
