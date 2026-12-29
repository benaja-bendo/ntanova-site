<?php

namespace App\Policies;

use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\User;

class CampusPolicy
{
    public function entrer(User $user, Campus $campus, ?SchoolMembership $mandat = null): bool
    {
        if ($mandat?->estIntervention()) {
            return $campus->isActive() && $campus->institution_id === $mandat->institution_id;
        }

        $reel = Campus::query()->ouvert()->find($campus->getKey());

        return $reel !== null && $user->schoolMemberships()->open()
            ->when($mandat, fn ($query) => $query->whereKey($mandat->getKey()))
            ->covering($reel)->exists();
    }

    public function view(User $user, Campus $campus, ?SchoolMembership $mandat = null): bool
    {
        return Campus::query()->visiblesPar($user, $mandat)->whereKey($campus->getKey())->exists();
    }

    public function propose(User $user, Campus $campus, ?SchoolMembership $mandat = null): bool
    {
        return Campus::query()->visiblesPar($user, $mandat, PermissionEcole::ProposerSite)->whereKey($campus->getKey())->exists();
    }
}
