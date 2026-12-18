<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Un mandat d'école tel que la base le rend à la personne elle-même (`my_school_memberships`). */
final readonly class MandatConstate
{
    public function __construct(
        public string $ecole,
        /** Le site, ou null pour tout l'établissement. */
        public ?string $site,
        /** `responsable` ou `tient_la_page`. */
        public string $role,
        /** `actif` ou `suspendu`. */
        public string $statut,
    ) {}

    public function libelleDuRole(): string
    {
        return match ($this->role) {
            'responsable' => 'Responsable',
            'tient_la_page' => 'Tient la page',
            default => $this->role,
        };
    }
}
