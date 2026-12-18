<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Les invitations nominatives de la personne connectée. Le compte vient toujours de la session vivante : aucun
 * identifiant de compte, rôle, site ou adresse fourni par le navigateur ne fait autorité.
 */
interface InvitationsRecues
{
    /**
     * @return list<InvitationRecue>
     *
     * @throws SessionFermee|ServiceDIdentiteIndisponible
     */
    public function enAttente(Identite $identite): array;

    /** @throws ServiceDIdentiteIndisponible */
    public function repondre(Identite $identite, string $invitation, bool $accepter): ReponseAInvitation;
}
