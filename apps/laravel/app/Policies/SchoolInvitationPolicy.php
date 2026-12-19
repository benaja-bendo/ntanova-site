<?php

namespace App\Policies;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Les droits sur les invitations d'école, par délégation : un directeur invite, voit et annule
 * seulement des gestionnaires de page dans son périmètre ; une invitation est aussi lisible par son destinataire,
 * dont l'adresse est confirmée. Les mandats et l'invitation sont relus en base à chaque appel. Le rôle Spatie
 * « administrateur » ne donne ici aucun droit : l'administration passe par ses routes, derrière son middleware.
 */
class SchoolInvitationPolicy
{
    /**
     * Entrer dans l'écran des invitations d'une école : être directeur, avec un mandat ouvert.
     */
    public function viewAny(User $user): bool
    {
        return SchoolMembership::query()
            ->open()
            ->where('user_id', $user->getKey())
            ->where('role', RoleEcole::Directeur->value)
            ->whereHas('institution', fn (Builder $etablissement) => $etablissement->withoutTrashed())
            ->exists();
    }

    /**
     * Inviter ce rôle sur ce site : un directeur invite seulement un gestionnaire de page,
     * sur un site actif de son périmètre. Un directeur ne se délègue jamais.
     */
    public function create(User $user, RoleEcole $role, ?Campus $site, ?SchoolMembership $mandat = null): bool
    {
        if ($role !== RoleEcole::GestionnaireDePage || $site === null) {
            return false;
        }

        return Campus::query()->directedBy($user, $mandat)->whereKey($site->getKey())->exists();
    }

    /**
     * Voir l'invitation : son destinataire (adresse confirmée) ou le directeur du périmètre.
     */
    public function view(User $user, SchoolInvitation $invitation): bool
    {
        $destinataire = User::query()->whereKey($user->getKey())->whereNotNull('email_verified_at')->first();

        return SchoolInvitation::query()
            ->whereKey($invitation->getKey())
            ->where(function (Builder $requete) use ($user, $destinataire): void {
                $requete->whereIn('id', $this->deLaDirection($user)->select('id'));

                if ($destinataire !== null) {
                    $requete->orWhere(fn (Builder $adressee) => $adressee->addressedTo($destinataire->email, $destinataire->id));
                }
            })
            ->exists();
    }

    /**
     * Annuler l'invitation : le directeur du périmètre (l'administrateur annule par ses routes).
     */
    public function cancel(User $user, SchoolInvitation $invitation): bool
    {
        return $this->deLaDirection($user)->whereKey($invitation->getKey())->exists();
    }

    /**
     * Renvoyer le courrier : les mêmes personnes que pour annuler.
     */
    public function resend(User $user, SchoolInvitation $invitation): bool
    {
        return $this->cancel($user, $invitation);
    }

    /**
     * @return Builder<SchoolInvitation>
     */
    private function deLaDirection(User $user): Builder
    {
        return SchoolInvitation::query()->managedBy($user);
    }
}
