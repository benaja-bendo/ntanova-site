<?php

namespace App\Actions\Invitations;

use App\Enums\StatutInvitation;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\User;
use App\Notifications\InvitationEcole;

class RenvoyerInvitation
{
    use GesteInvitation;

    public function __construct(private ClotureInvitation $cloture, private JournaliseInvitation $journal) {}

    /**
     * Remet le courrier d'une invitation en attente. L'échéance ne bouge pas, sauf geste explicite
     * de l'administrateur qui la repousse à quatorze jours d'aujourd'hui.
     *
     * @throws InvitationImpossible
     */
    public function handle(SchoolInvitation $invitation, User $auteur, bool $prolonger = false): SchoolInvitation
    {
        if ($prolonger && ! $auteur->peutEnInterne('acces')) {
            throw InvitationImpossible::nonAutorisee();
        }

        $verrouillee = $this->enTransaction(function () use ($invitation, $auteur, $prolonger) {
            $verrouillee = SchoolInvitation::query()->lockForUpdate()->findOrFail($invitation->getKey());

            $refus = match (true) {
                $verrouillee->status === StatutInvitation::Acceptee => InvitationImpossible::dejaAcceptee(),
                $verrouillee->status === StatutInvitation::Annulee => InvitationImpossible::annulee(),
                $verrouillee->isExpired() => InvitationImpossible::expiree(),
                default => null,
            };

            if ($refus !== null) {
                if ($verrouillee->status === StatutInvitation::EnAttente) {
                    $this->cloture->expirer($verrouillee);
                }

                return $refus;
            }

            if ($prolonger) {
                $verrouillee->expires_at = now()->addDays(SchoolInvitation::VALIDITE_EN_JOURS);
                $verrouillee->bornerAuDepartDeLInvitant();
                $verrouillee->save();
            }

            $this->journal->handle('renvoye', $verrouillee, $auteur, $verrouillee->status, null, ['prolongee' => $prolonger]);

            return $verrouillee;
        });

        InvitationEcole::envoyer($verrouillee);

        $invitation->setRawAttributes($verrouillee->getAttributes(), true);

        return $invitation;
    }
}
