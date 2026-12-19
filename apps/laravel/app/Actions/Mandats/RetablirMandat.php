<?php

namespace App\Actions\Mandats;

use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolMembership;
use App\Models\User;

class RetablirMandat extends ChangeStatutMandat
{
    /**
     * @throws MandatImpossible
     */
    public function handle(SchoolMembership $mandat, ?User $auteur = null): SchoolMembership
    {
        return $this->appliquer($mandat, null, $auteur);
    }

    protected function cible(): StatutMandat
    {
        return StatutMandat::Actif;
    }

    protected function geste(): string
    {
        return 'retabli';
    }

    protected function accepte(StatutMandat $actuel): bool
    {
        return $actuel === StatutMandat::Suspendu;
    }
}
