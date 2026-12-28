<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Str;

/** Ce qu’un écran montre de la personne connectée. Les trois espaces lisent ceci, et rien de plus. */
final readonly class PersonneConnectee
{
    private const NOM_COURT = 28;

    private function __construct(public string $nom, public string $courriel) {}

    public static function de(User $compte): self
    {
        return new self(Str::squish($compte->name), $compte->email);
    }

    public function initiale(): string
    {
        return Str::upper(Str::substr($this->nom, 0, 1));
    }

    /** Ici, beaucoup écrivent leur nom de famille d’abord : on salue avec le nom entier, ou sans nom s’il est trop long. */
    public function salutation(): string
    {
        return $this->nom !== '' && Str::length($this->nom) <= self::NOM_COURT ? 'Bonjour, '.$this->nom : 'Bonjour';
    }
}
