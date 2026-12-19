<?php

namespace App\Policies;

use App\Enums\PermissionEcole;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;

class InstitutionPolicy
{
    public function view(User $user, Institution $institution, ?SchoolMembership $mandat = null): bool
    {
        return Institution::query()->visiblesPar($user, $mandat)->whereKey($institution->getKey())->exists();
    }

    public function propose(User $user, Institution $institution, ?SchoolMembership $mandat = null): bool
    {
        return Institution::query()->visiblesPar($user, $mandat, PermissionEcole::ProposerCommun)->whereKey($institution->getKey())->exists();
    }
}
