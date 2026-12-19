<?php

namespace App\Actions\Invitations;

use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\User;

class RefuserInvitation
{
    use GesteInvitation;

    public function __construct(private ClotureInvitation $cloture) {}

    /**
     * Le destinataire (adresse confirmée) refuse son invitation : elle est close comme annulée, par lui,
     * sans justification. Rejouer le refus ne change rien. Une invitation inconnue ou destinée à une
     * autre adresse est « introuvable ».
     *
     * @throws InvitationImpossible
     */
    public function handle(string $invitationId, User $compte): SchoolInvitation
    {
        return $this->enTransaction(function () use ($invitationId, $compte) {
            $compte = $this->destinataireConfirme($compte);
            $invitation = $this->invitationAdressee($invitationId, $compte);

            if ($invitation->status === StatutInvitation::Annulee) {
                return $invitation->cancelled_by === $compte->getKey() ? $invitation : InvitationImpossible::annulee();
            }

            if ($invitation->status === StatutInvitation::Acceptee) {
                return InvitationImpossible::dejaAcceptee();
            }

            if ($invitation->isExpired()) {
                if ($invitation->status === StatutInvitation::EnAttente) {
                    $this->cloture->expirer($invitation);
                }

                return InvitationImpossible::expiree();
            }

            $this->cloture->annuler($invitation, $compte, null, 'refuse');

            return $invitation;
        });
    }
}
