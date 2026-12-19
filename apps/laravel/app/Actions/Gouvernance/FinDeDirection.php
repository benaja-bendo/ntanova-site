<?php

namespace App\Actions\Gouvernance;

use App\Actions\Invitations\ClotureInvitation;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;

class FinDeDirection
{
    public function __construct(private ClotureInvitation $cloture) {}

    public function handle(SchoolMembership $sortant, ?User $acteur): void
    {
        if ($sortant->role !== RoleEcole::Directeur) {
            return;
        }
        $invitations = SchoolInvitation::query()->where('inviter_membership_id', $sortant->id)
            ->where('status', StatutInvitation::EnAttente)->orderBy('id')->lockForUpdate()->get();
        foreach ($invitations as $invitation) {
            $this->cloture->annuler($invitation, $acteur, 'Fin du mandat ayant autorisé cette invitation.');
        }
    }
}
