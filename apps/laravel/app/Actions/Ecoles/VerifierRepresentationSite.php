<?php

namespace App\Actions\Ecoles;

use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Détermine si un site est dépourvu de représentation scolaire vérifiée ou ambiguë (règle D1).
 * Une simple création de compte ou un signalement ne constitue jamais une représentation.
 */
final class VerifierRepresentationSite
{
    /** Un accès suspendu ou à venir reste un compte : personne ne décide à la place de cette école. */
    public function aUnCompte(Campus $site): bool
    {
        return SchoolMembership::query()
            ->where('institution_id', $site->institution_id)
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site->id))
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }

    /** Ce que NTanova prépare pour cette page passe d'abord par l'école. */
    public function ecoleConfirme(Campus $site): bool
    {
        return $site->publication === Publication::Publiee && $site->public_number !== null && $this->aUnCompte($site);
    }

    /** Une demande préparée quand l'école n'avait pas de compte ne se publie plus sans elle. */
    public function exigerSansCompte(Campus $site): void
    {
        if ($this->ecoleConfirme($site)) {
            throw ValidationException::withMessages(['representation' => 'Cette école a maintenant un compte : envoyez-lui cette demande, elle la confirmera.']);
        }
    }

    /**
     * Les personnes qui peuvent répondre aujourd'hui, jamais l'auteur de la correction. Ce qui est commun à plusieurs
     * sites revient à la direction de l'établissement.
     *
     * @return Collection<int,User>
     */
    public function quiConfirme(Campus $site, bool $commun = false, ?string $auteurId = null): Collection
    {
        return User::query()->whereNotNull('email_verified_at')
            ->when($auteurId, fn ($q) => $q->whereKeyNot($auteurId))
            ->whereIn('id', SchoolMembership::query()->open()->covering($site)
                ->permet($commun ? PermissionEcole::ProposerCommun : PermissionEcole::ProposerSite)
                ->when($commun && Campus::query()->active()->where('institution_id', $site->institution_id)->whereKeyNot($site->id)->exists(),
                    fn ($q) => $q->whereNull('campus_id'))
                ->select('user_id'))
            ->get();
    }

    public function motifBlocage(Campus $site): ?string
    {
        if ($this->aUnCompte($site)) {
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
