<?php

namespace App\Policies;

use App\Models\Institution;
use App\Models\User;

/**
 * Les droits sur un établissement lui-même (rubriques communes) : seul un directeur
 * de tout l'établissement les a. Les mandats sont relus en base à chaque appel et
 * le rôle Spatie « administrateur » ne donne ici aucun droit.
 */
class InstitutionPolicy
{
    /**
     * Voir la fiche et ses rubriques privées.
     */
    public function view(User $user, Institution $institution): bool
    {
        return $this->directsInstitution($user, $institution);
    }

    /**
     * Proposer une correction de page.
     */
    public function propose(User $user, Institution $institution): bool
    {
        return $this->directsInstitution($user, $institution);
    }

    private function directsInstitution(User $user, Institution $institution): bool
    {
        if (! Institution::query()->whereKey($institution->getKey())->exists()) {
            return false;
        }

        return $user->schoolMemberships()
            ->open()
            ->directingInstitution($institution)
            ->exists();
    }
}
