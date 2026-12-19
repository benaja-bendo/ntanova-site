<?php

namespace App\Actions\Invitations;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Cette personne peut-elle, maintenant, inviter ce rôle sur ce site ? Le compte et ses mandats sont relus en base.
 * Un administrateur invite les deux rôles ; un directeur seulement des gestionnaires de page dans son périmètre.
 */
class DroitDInviter
{
    public function handle(string $invitantId, RoleEcole $role, ?Campus $site, ?string $mandatId = null, ?bool $administration = null): bool
    {
        $invitant = User::query()->find($invitantId);

        if ($invitant === null || ! in_array($role, [RoleEcole::Directeur, RoleEcole::GestionnaireDePage], true)) {
            return false;
        }

        if ($mandatId !== null) {
            $mandat = $invitant->schoolMemberships()->open()->sharedLock()->find($mandatId);

            return $mandat !== null && Gate::forUser($invitant)->allows('create', [SchoolInvitation::class, $role, $site, $mandat]);
        }

        if ($administration !== false && $invitant->peutEnInterne('acces')) {
            return true;
        }

        return $administration !== true && Gate::forUser($invitant)->allows('create', [SchoolInvitation::class, $role, $site]);
    }
}
