<?php

namespace App\Actions\Mandats;

use App\Enums\StatutMandat;
use App\Models\SchoolMembership;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/**
 * Écrit l'entrée du journal « mandats » d'un geste. Jamais d'adresse e-mail ni de secret :
 * les comptes sont désignés par leur identifiant.
 */
class JournaliseMandat
{
    public function handle(
        string $geste,
        SchoolMembership $mandat,
        ?StatutMandat $ancienStatut,
        ?User $auteur,
        ?string $motif = null,
    ): Activity {
        $logger = activity('mandats')->performedOn($mandat);

        $auteur === null ? $logger->causedByAnonymous() : $logger->causedBy($auteur);

        /** @var Activity $entree */
        $entree = $logger
            ->event($geste)
            ->withProperties([
                'par' => $auteur === null ? 'console' : 'compte',
                'beneficiaire' => $mandat->user_id,
                'role' => $mandat->role->value,
                'etablissement' => $mandat->institution_id,
                'site' => $mandat->campus_id,
                'ancien_statut' => $ancienStatut?->value,
                'nouveau_statut' => $mandat->status->value,
                'motif' => $motif,
            ])
            ->log('mandat '.$geste);

        return $entree;
    }
}
