<?php

namespace App\Actions\Mandats;

use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolMembership;
use App\Models\User;

class RetirerMandat extends ChangeStatutMandat
{
    public const DEPART = 'Restitution volontaire.';

    public const PASSATION = 'Passation de direction acceptée.';

    public const FIN_PREVUE = 'Fin programmée de la direction.';

    public const ECHEANCE = 'Échéance de la précédente attribution.';

    /** Les raisons d'un départ normal, écrites par l'application : ce que la direction a confirmé reste vrai après elle. */
    public const DEPARTS = [self::DEPART, self::PASSATION, self::FIN_PREVUE, self::ECHEANCE];

    /**
     * @throws MandatImpossible
     */
    public function handle(SchoolMembership $mandat, string $motif, ?User $auteur = null): SchoolMembership
    {
        return $this->appliquer($mandat, $this->motifValide($motif), $auteur);
    }

    protected function cible(): StatutMandat
    {
        return StatutMandat::Retire;
    }

    protected function geste(): string
    {
        return 'retire';
    }

    protected function accepte(StatutMandat $actuel): bool
    {
        return $actuel !== StatutMandat::Retire;
    }
}
