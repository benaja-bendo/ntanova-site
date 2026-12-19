<?php

namespace App\Policies;

use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;

/**
 * Les droits sur un site : le directeur de tout l'établissement les a sur tous les sites
 * actifs, un directeur limité à un site et un gestionnaire seulement sur le leur. Les mandats
 * sont relus en base à chaque appel et le rôle Spatie « administrateur » ne donne ici aucun droit.
 */
class CampusPolicy
{
    /**
     * Voir la fiche et ses rubriques privées.
     */
    public function view(User $user, Campus $campus): bool
    {
        return $this->covers($user, $campus);
    }

    /**
     * Proposer une correction de page.
     */
    public function propose(User $user, Campus $campus): bool
    {
        return $this->covers($user, $campus);
    }

    private function covers(User $user, Campus $campus): bool
    {
        $isActive = Campus::query()->active()->whereKey($campus->getKey())->exists()
            && Institution::query()->whereKey($campus->institution_id)->exists();

        if (! $isActive) {
            return false;
        }

        return $user->schoolMemberships()
            ->open()
            ->covering($campus)
            ->exists();
    }
}
