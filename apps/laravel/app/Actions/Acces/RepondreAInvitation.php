<?php

declare(strict_types=1);

namespace App\Actions\Acces;

use App\Metier\Acces\Identite;
use App\Metier\Acces\InvitationsRecues;
use App\Metier\Acces\ReponseAInvitation;

/**
 * Accepter ou refuser une invitation nominative. Une seule fonction de la base par décision : elle est la transaction,
 * vérifie le destinataire, l'état, l'échéance et le site, puis ouvre le mandat ou clôt l'invitation et journalise.
 */
final readonly class RepondreAInvitation
{
    public function __construct(private InvitationsRecues $invitations) {}

    public function handle(Identite $personne, string $invitation, bool $accepter): ReponseAInvitation
    {
        return $this->invitations->repondre($personne, $invitation, $accepter);
    }
}
