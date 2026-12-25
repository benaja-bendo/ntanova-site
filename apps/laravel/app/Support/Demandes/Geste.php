<?php

namespace App\Support\Demandes;

/** La suite normale d'une demande : un bouton, son adresse, et ce qu'il envoie sans le montrer. */
final readonly class Geste
{
    public const RESTE_A_PUBLIER = 'Rien ne paraît encore : il restera à publier.';

    public const RESTE_A_RETIRER = 'Rien ne change encore : il restera à publier ce retrait.';

    /** @param array<string, string|int> $champs */
    public function __construct(
        public string $libelle,
        public string $adresse,
        public array $champs = [],
        public ?string $annonce = null,
        public ?string $ancre = null,
        public bool $lien = false,
        public bool $retrait = false,
        /** Ce qui restera à faire, dit sous le bouton. */
        public ?string $ensuite = null,
    ) {}
}
