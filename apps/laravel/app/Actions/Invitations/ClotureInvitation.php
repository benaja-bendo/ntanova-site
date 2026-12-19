<?php

namespace App\Actions\Invitations;

use App\Enums\StatutInvitation;
use App\Models\SchoolInvitation;
use App\Models\User;

/**
 * Les deux façons de clore une invitation en attente : l'expirer ou l'annuler. À appeler
 * dans une transaction, sur une invitation verrouillée et relue.
 */
class ClotureInvitation
{
    public function __construct(private JournaliseInvitation $journal) {}

    public function expirer(SchoolInvitation $invitation): void
    {
        $ancien = $invitation->status;
        $invitation->status = StatutInvitation::Expiree;
        $invitation->save();

        $this->journal->handle('expire', $invitation, null, $ancien);
    }

    /**
     * L'auteur nul désigne le système. Le geste « refuse » est celui du destinataire.
     */
    public function annuler(SchoolInvitation $invitation, ?User $auteur, ?string $motif, string $geste = 'annule'): void
    {
        $ancien = $invitation->status;
        $invitation->status = StatutInvitation::Annulee;
        $invitation->cancelled_at = now();
        $invitation->cancelled_by = $auteur?->getKey();
        $invitation->save();

        $this->journal->handle($geste, $invitation, $auteur, $ancien, $motif);
    }
}
