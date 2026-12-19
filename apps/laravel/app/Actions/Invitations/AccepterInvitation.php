<?php

namespace App\Actions\Invitations;

use App\Actions\Gouvernance\PasserDirection;
use App\Actions\Mandats\AccorderMandat;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;

class AccepterInvitation
{
    use GesteInvitation;

    public function __construct(
        private ClotureInvitation $cloture,
        private JournaliseInvitation $journal,
        private DroitDInviter $droit,
        private AccorderMandat $mandats,
        private PasserDirection $direction,
    ) {}

    /**
     * Le destinataire, adresse confirmée, accepte : tout est relu dans une transaction avec verrou (invitation en
     * attente et non échue, lieu toujours actif, invitant toujours en droit d'inviter), puis le mandat s'ouvre.
     * Rejouée, l'acceptation rend le même mandat. Un lieu ou un invitant qui n'est plus valable annule
     * l'invitation ; une invitation échue passe à « expirée ».
     *
     * @throws InvitationImpossible
     * @throws MandatImpossible
     */
    public function handle(string $invitationId, User $compte): SchoolMembership
    {
        return $this->enTransaction(function () use ($invitationId, $compte) {
            $compte = $this->destinataireConfirme($compte);
            $invitation = $this->invitationAdressee($invitationId, $compte);

            $refus = match (true) {
                $invitation->status === StatutInvitation::Acceptee && $invitation->accepted_by === $compte->getKey() => null,
                $invitation->status === StatutInvitation::Acceptee => InvitationImpossible::dejaAcceptee(),
                $invitation->status === StatutInvitation::Annulee => InvitationImpossible::annulee(),
                $invitation->isExpired() => InvitationImpossible::expiree(),
                default => null,
            };

            if ($refus !== null) {
                if ($invitation->status === StatutInvitation::EnAttente) {
                    $this->cloture->expirer($invitation);
                }

                return $refus;
            }

            if ($invitation->status === StatutInvitation::Acceptee) {
                return SchoolMembership::query()->findOrFail($invitation->membership_id);
            }

            $institution = Institution::query()->when($invitation->role === RoleEcole::Directeur, fn ($q) => $q->lockForUpdate(), fn ($q) => $q->sharedLock())->find($invitation->institution_id);
            $site = $invitation->campus_id === null ? null : Campus::query()->when($invitation->role !== RoleEcole::GestionnaireDePage, fn ($q) => $q->ouvert(), fn ($q) => $q->active())->sharedLock()->find($invitation->campus_id);

            if ($institution === null || ($invitation->campus_id !== null && ($site === null || $site->institution_id !== $institution->getKey()))) {
                $this->cloture->annuler($invitation, null, 'Le site ou l’établissement n’est plus disponible.');

                return InvitationImpossible::lieuInactif();
            }

            if ($invitation->role === RoleEcole::Directeur) {
                try {
                    $mandat = $this->direction->accepter($invitation, $compte);
                } catch (InvitationImpossible $refus) {
                    $this->cloture->annuler($invitation, null, 'La désignation n’est plus valable.');

                    return $refus;
                }
            } else {
                $this->verrouillerLesMandatsDeLInvitant($invitation->invited_by);

                if ($invitation->invited_by === $compte->getKey()
                    || ($invitation->role === RoleEcole::Personnel && (! $site || ! $this->droit->delegation($invitation, $site)))
                    || ! $this->droit->handle($invitation->invited_by, $invitation->role, $site, $invitation->inviter_membership_id, $invitation->from_administration)) {
                    $this->cloture->annuler($invitation, null, 'La personne qui a invité n’a plus le droit de le faire.');

                    return InvitationImpossible::invitantSansDroit();
                }

                if ($this->suspenduDepuisLEnvoi($invitation, $compte)) {
                    $this->cloture->annuler($invitation, null, 'Une suspension est intervenue depuis l’envoi.');

                    return InvitationImpossible::suspensionDepuisLEnvoi();
                }

                $mandat = $this->mandats->handle($compte, $invitation->role, $institution, $site, User::query()->findOrFail($invitation->invited_by), $invitation);

            }
            $invitation->status = StatutInvitation::Acceptee;
            $invitation->accepted_at = now();
            $invitation->accepted_by = $compte->getKey();
            $invitation->membership_id = $mandat->getKey();
            $invitation->save();

            $this->journal->handle('accepte', $invitation, $compte, StatutInvitation::EnAttente);

            return $mandat;
        });
    }

    /**
     * Une mission suspendue puis arrivée à échéance ne renaît pas d'une invitation envoyée avant la suspension.
     * Avant l'échéance, l'invitation reste en attente : AccorderMandat la refuse.
     */
    private function suspenduDepuisLEnvoi(SchoolInvitation $invitation, User $compte): bool
    {
        return SchoolMembership::query()->where('user_id', $compte->getKey())->where('institution_id', $invitation->institution_id)
            ->where('campus_id', $invitation->campus_id)->where('role', $invitation->role)->where('school_function_id', $invitation->school_function_id)
            ->where('status', StatutMandat::Suspendu)->where('ends_at', '<=', now())->where('status_changed_at', '>=', $invitation->created_at)->exists();
    }

    /**
     * Les mandats ouverts de l'invitant sont verrouillés en lecture avant de juger son droit : un retrait ou une
     * suspension en cours se termine d'abord (le mandat n'est alors plus ouvert), et aucun ne se glisse entre
     * le jugement et l'ouverture du mandat. Ordre des verrous de l'acceptation : invitation, lieu, mandats de l'invitant, puis compte bénéficiaire.
     */
    private function verrouillerLesMandatsDeLInvitant(string $invitantId): void
    {
        SchoolMembership::query()->open()->where('user_id', $invitantId)->sharedLock()->get();
    }
}
