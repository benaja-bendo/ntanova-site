<?php

namespace App\Actions\Invitations;

use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\User;
use Illuminate\Support\Str;

class AnnulerInvitation
{
    use GesteInvitation;

    public function __construct(private ClotureInvitation $cloture) {}

    /**
     * Annule une invitation en attente, ou la relève expirée avant sa date : la direction en place garde alors son poste. Rejouer le geste ne change rien. Le droit d'annuler se vérifie avant
     * (Policy pour un directeur, middleware pour l'administration).
     *
     * @throws InvitationImpossible
     */
    public function handle(SchoolInvitation $invitation, string $motif, User $auteur): SchoolInvitation
    {
        $motif = trim($motif);

        if (Str::length($motif) < 3 || Str::length($motif) > 500) {
            throw InvitationImpossible::motifManquant();
        }

        $verrouillee = $this->enTransaction(function () use ($invitation, $motif, $auteur) {
            $verrouillee = SchoolInvitation::query()->lockForUpdate()->findOrFail($invitation->getKey());

            if ($verrouillee->status === StatutInvitation::Annulee) {
                return $verrouillee;
            }

            if ($verrouillee->status === StatutInvitation::Acceptee) {
                return InvitationImpossible::dejaAcceptee();
            }

            if ($verrouillee->isExpired()) {
                if ($verrouillee->status === StatutInvitation::EnAttente) {
                    $this->cloture->expirer($verrouillee);
                }
                if (! $verrouillee->directionSurLeDepart()) {
                    return InvitationImpossible::expiree();
                }
            }

            $this->cloture->annuler($verrouillee, $auteur, $motif);

            return $verrouillee;
        });

        $invitation->setRawAttributes($verrouillee->getAttributes(), true);

        return $invitation;
    }
}
