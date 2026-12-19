<?php

namespace App\Actions\Invitations;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Cette personne peut-elle, maintenant, inviter ce rôle sur ce site ? Le compte et ses mandats sont relus en base.
 * Le contrôle des nominations est confié à AutoriteDirection, y compris à l’acceptation.
 */
class DroitDInviter
{
    public function handle(string $invitantId, RoleEcole $role, ?Campus $site, ?string $mandatId = null, ?bool $administration = null): bool
    {
        $invitant = User::query()->find($invitantId);

        if ($role === RoleEcole::Personnel) {
            return $invitant && $mandatId && $site && ! $administration && SchoolMembership::query()->disponibles($invitant)
                ->where('role', RoleEcole::Directeur)->covering($site)->sharedLock()->find($mandatId) !== null;
        }
        if ($invitant === null || $role !== RoleEcole::GestionnaireDePage) {
            return false;
        }

        if ($mandatId !== null) {
            $mandat = $invitant->schoolMemberships()->open()->sharedLock()->find($mandatId);

            return $mandat !== null && Gate::forUser($invitant)->allows('create', [SchoolInvitation::class, $role, $site, $mandat]);
        }

        if ($administration !== false && $invitant->peutEnInterne('acces')) {
            return $site && ! SchoolMembership::query()->covering($site)
                ->where('role', RoleEcole::Directeur)->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
        }

        return $administration !== true && Gate::forUser($invitant)->allows('create', [SchoolInvitation::class, $role, $site]);
    }

    public function delegation(SchoolInvitation $invitation, Campus $site): bool
    {
        $direction = SchoolMembership::query()->open()->where('role', RoleEcole::Directeur)->where('user_id', $invitation->invited_by)
            ->covering($site)->sharedLock()->find($invitation->inviter_membership_id);
        $fonction = SchoolFunction::query()->pourSite($site)->sharedLock()->find($invitation->school_function_id);
        $fin = $invitation->access_ends_at;

        return $direction && $fonction && $fonction->revision === $invitation->function_revision
            && (! $fin || $fin->isFuture())
            // La durée se borne à l’envoi. Un départ daté ensuite n’annule rien avant son heure.
            && ($invitation->exists || ! $direction->ends_at || ($fin && $fin->lte($direction->ends_at)))
            && (! $fin || ! $invitation->access_starts_at || $fin->gt($invitation->access_starts_at));
    }
}
