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
    public function entrer(User $user, Campus $campus): bool
    {
        $reel = Campus::query()->ouvert()->find($campus->getKey());

        return $reel !== null && $user->schoolMemberships()->open()->covering($reel)->exists();
    }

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

    /**
     * Le site est relu en base : un modèle dont l'établissement aurait été falsifié ne change rien.
     */
    private function covers(User $user, Campus $campus): bool
    {
        $reel = Campus::query()->active()->whereKey($campus->getKey())->first();

        if ($reel === null || ! Institution::query()->whereKey($reel->institution_id)->exists()) {
            return false;
        }

        return $user->schoolMemberships()
            ->open()
            ->covering($reel)
            ->exists();
    }
}
