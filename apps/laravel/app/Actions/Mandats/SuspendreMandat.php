<?php

namespace App\Actions\Mandats;

use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolMembership;
use App\Models\User;

class SuspendreMandat extends ChangeStatutMandat
{
    /**
     * @throws MandatImpossible
     */
    public function handle(SchoolMembership $mandat, string $motif, ?User $auteur = null): SchoolMembership
    {
        return $this->appliquer($mandat, $this->motifValide($motif), $auteur);
    }

    protected function cible(): StatutMandat
    {
        return StatutMandat::Suspendu;
    }

    protected function geste(): string
    {
        return 'suspendu';
    }

    protected function accepte(StatutMandat $actuel): bool
    {
        return $actuel === StatutMandat::Actif;
    }
}
