<?php

namespace App\Actions\Invitations;

use App\Actions\Mandats\DeleguerFonction;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * « Renvoyer », vu par une direction : encore en attente, la même invitation repart ; expirée, une neuve la remplace,
 * avec les contrôles et les limites d'une première invitation. Une seule reste valable à la fois.
 */
final class RenvoyerDepuisLEcole
{
    use GesteInvitation;

    public function __construct(private RenvoyerInvitation $renvoyer, private InviterDansUneEcole $inviter, private DeleguerFonction $deleguer,
        private DroitDInviter $droit, private ClotureInvitation $cloture) {}

    /** @throws InvitationImpossible */
    public function handle(SchoolInvitation $invitation, User $acteur, SchoolMembership $direction): SchoolInvitation
    {
        if ($invitation->effectiveStatus() === StatutInvitation::EnAttente) {
            return $this->enAttente($invitation, $acteur);
        }
        if ($invitation->effectiveStatus() !== StatutInvitation::Expiree) {
            return $this->renvoyer->handle($invitation, $acteur);
        }
        if (SchoolInvitation::query()->where('email', $invitation->email)->where('institution_id', $invitation->institution_id)->where('campus_id', $invitation->campus_id)
            ->where('role', $invitation->role)->where('school_function_id', $invitation->school_function_id)->where('created_at', '>', $invitation->created_at)
            ->whereKeyNot($invitation->id)->exists()) {
            throw InvitationImpossible::remplacee();
        }
        if ($invitation->role === RoleEcole::GestionnaireDePage) {
            return $this->inviter->handle($acteur, $invitation->email, $invitation->role, $invitation->institution, $invitation->campus, mandat: $direction);
        }
        if ($invitation->fonction?->revision !== $invitation->function_revision) {
            throw InvitationImpossible::accesChange();
        }
        if ($invitation->access_ends_at?->isPast()) {
            throw InvitationImpossible::datesPassees();
        }
        $date = fn (?Carbon $le): ?string => $le?->isFuture() ? $le->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i') : null;

        return $this->deleguer->handle($acteur, $direction->id, ['email' => $invitation->email, 'site' => $invitation->campus_id, 'fonction' => $invitation->school_function_id,
            'version' => $invitation->function_revision, 'debut' => $date($invitation->access_starts_at), 'fin' => $date($invitation->access_ends_at)]);
    }

    /** Ce que l'acceptation refuserait ne repart pas : l'invitation s'annule tout de suite, et la direction le sait. */
    private function enAttente(SchoolInvitation $invitation, User $acteur): SchoolInvitation
    {
        $cle = 'invitations:'.$acteur->getKey();
        if (RateLimiter::tooManyAttempts($cle, InviterDansUneEcole::LIMITE_PAR_HEURE)) {
            throw InvitationImpossible::trop();
        }
        $this->enTransaction(function () use ($invitation, $acteur): ?InvitationImpossible {
            $verrouillee = SchoolInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            $site = $verrouillee->campus()->first();
            if (! $verrouillee->isPending() || ($site && SchoolInvitation::query()->encoreOffertes()->whereKey($verrouillee->id)->exists()
                && $this->droit->handle($verrouillee->invited_by, $verrouillee->role, $site, $verrouillee->inviter_membership_id, $verrouillee->from_administration)
                && ($verrouillee->role !== RoleEcole::Personnel || $this->droit->delegation($verrouillee, $site)))) {
                return null;
            }
            $this->cloture->annuler($verrouillee, $acteur, 'Elle ne pouvait plus être acceptée au moment du renvoi.');

            return InvitationImpossible::plusValable();
        });
        $renvoyee = $this->renvoyer->handle($invitation, $acteur);
        RateLimiter::hit($cle, 3600);

        return $renvoyee;
    }
}
