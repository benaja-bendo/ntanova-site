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
            return 'Une direction ou un mandat scolaire existe déjà pour ce site : appliquez le circuit de relecture ordinaire.';
        }

        $aPromoteur = SchoolOwnership::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('revoked_at')
            ->exists();

        if ($aPromoteur) {
            return 'Un titre de promoteur existe déjà pour cet établissement : appliquez le circuit ordinaire.';
        }

        $aDemandeRepresentation = RepresentationRequest::query()
            ->where('campus_id', $site->id)
            ->whereIn('status', ['envoyee', 'precision'])
            ->exists();

        if ($aDemandeRepresentation) {
            return 'Une demande de représentation est en cours d’examen pour cet établissement : l’exception fondateur ne s’applique pas.';
        }

        $aLitige = GovernanceCase::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('closed_at')
            ->exists();

        if ($aLitige) {
            return 'Un dossier de gouvernance ou de litige est ouvert pour cet établissement : l’exception fondateur est suspendue.';
        }

        $aInvitation = SchoolInvitation::query()
            ->encoreOffertes()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->exists();

        if ($aInvitation) {
            return 'Une invitation nominative est en attente d’acceptation pour ce site : passez par le circuit ordinaire.';
        }

        return null;
    }

    public function estSansRepresentation(Campus $site): bool
    {
        return $this->motifBlocage($site) === null;
    }
}
