<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use App\Metier\Annuaire\Accueil\Jour;

/**
 * Une invitation en attente à l'adresse confirmée de la personne connectée, telle que la base la rend
 * (`my_school_invitations`). Aucun champ ne fait autorité : la décision est revérifiée par la base.
 */
final readonly class InvitationRecue
{
    public function __construct(
        public string $id,
        public string $ecole,
        /** Le site, ou null pour tout l'établissement. */
        public ?string $site,
        /** `responsable` ou `tient_la_page`. */
        public string $role,
        /** Le dernier jour pour répondre, à l'heure du Congo. */
        public Jour $echeance,
        /** Délégation notée par NTanova : proposer ou retirer le numéro public du site (`can_authorize_public_phone`). */
        public bool $numeroPublic,
    ) {}

    public function libelleDuRole(): string
    {
        return RoleDEcole::libelleDe($this->role);
    }
}
