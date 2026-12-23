<?php

namespace App\Actions\Ecoles;

use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;

/**
 * Détermine si un site est dépourvu de représentation scolaire vérifiée ou ambiguë (règle D1).
 * Une simple création de compte ou un signalement ne constitue jamais une représentation.
 */
final class VerifierRepresentationSite
{
    public function motifBlocage(Campus $site): ?string
    {
        $aMandat = SchoolMembership::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();

        if ($aMandat) {
            return 'Cette école a un compte : c’est à elle de confirmer.';
        }

        $aPromoteur = SchoolOwnership::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('revoked_at')
            ->exists();

        if ($aPromoteur) {
            return 'Cette école a un promoteur enregistré : c’est à lui de confirmer.';
        }

        $aDemandeRepresentation = RepresentationRequest::query()
            ->where('campus_id', $site->id)
            ->whereIn('status', ['envoyee', 'precision'])
            ->exists();

        if ($aDemandeRepresentation) {
            return 'Une personne demande à représenter cette école. Traitez d’abord sa demande.';
        }

        $aLitige = GovernanceCase::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('closed_at')
            ->exists();

        if ($aLitige) {
            return 'Un litige est ouvert sur cette école. Rien ne se publie sans elle tant qu’il dure.';
        }

        $aInvitation = SchoolInvitation::query()
            ->encoreOffertes()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->exists();

        if ($aInvitation) {
            return 'Une invitation attend la réponse de cette école. Attendez sa réponse, ou annulez l’invitation.';
        }

        return null;
    }

    public function estSansRepresentation(Campus $site): bool
    {
        return $this->motifBlocage($site) === null;
    }
}
