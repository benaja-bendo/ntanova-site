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
        /** Délégation du numéro public du site (`can_authorize_public_phone`), pour « Tient la page » seulement. */
        public bool $numeroPublic = false,
    ) {}

    public function libelleDuRole(): string
    {
        return RoleDEcole::libelleDe($this->role);
    }
}
