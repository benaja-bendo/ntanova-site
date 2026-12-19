<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;

class CloreInvitationsScolaires
{
    /** La fin d'un mandat annule ses invitations, y compris si l'essai est en pause. */
    public function handle(SchoolMembership $sortant, ?User $acteur): void
    {
        $liens = AcademicLink::query()->where('membership_id', $sortant->id)->where('status', 'invitation')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($liens as $lien) {
            $lien->retirer($acteur);
        }
        $attente = TeachingAssignment::query()->where('membership_id', $sortant->id)->whereNull('accepted_at')
            ->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($attente as $invitation) {
            $invitation->retirer($acteur);
        }
    }
}
