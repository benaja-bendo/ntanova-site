<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicLink;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Carbon;

class CloreInvitationsScolaires
{
    /** Un départ daté borne la réponse, sans rien annuler avant son heure. */
    public function bornerAuDepart(SchoolMembership $sortant, Carbon $depart): void
    {
        AcademicLink::query()->where('membership_id', $sortant->id)->where('status', 'invitation')
            ->where('invitation_expires_at', '>', $depart)->update(['invitation_expires_at' => $depart]);
        TeachingAssignment::query()->where('membership_id', $sortant->id)->whereNull('accepted_at')->whereNull('revoked_at')
            ->where('invitation_expires_at', '>', $depart)->update(['invitation_expires_at' => $depart]);
    }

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
