<?php

namespace App\Actions\Invitations;

use App\Enums\StatutInvitation;
use App\Models\SchoolInvitation;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/**
 * Écrit l'entrée du journal « invitations » d'un geste. Jamais l'adresse e-mail invitée, la note de
 * vérification ni aucune donnée personnelle : les comptes et les lieux sont désignés par leur identifiant.
 */
class JournaliseInvitation
{
    /**
     * @param  array<string, mixed>  $complement
     */
    public function handle(
        string $geste,
        SchoolInvitation $invitation,
        ?User $auteur,
        ?StatutInvitation $ancienStatut,
        ?string $motif = null,
        array $complement = [],
    ): Activity {
        $logger = activity('invitations')->performedOn($invitation);

        $auteur === null ? $logger->causedByAnonymous() : $logger->causedBy($auteur);

        /** @var Activity $entree */
        $entree = $logger
            ->event($geste)
            ->withProperties([
                'par' => $auteur === null ? 'systeme' : 'compte',
                'invitant' => $invitation->invited_by,
                'role' => $invitation->role->value,
                'etablissement' => $invitation->institution_id,
                'site' => $invitation->campus_id,
                'canal' => $invitation->verification_channel?->value,
                'ancien_statut' => $ancienStatut?->value,
                'nouveau_statut' => $invitation->status->value,
                'motif' => $motif,
                'mandat' => $invitation->membership_id,
                ...$complement,
            ])
            ->log('invitation '.$geste);

        return $entree;
    }
}
