<?php

namespace App\Actions\Gouvernance;

use App\Actions\Invitations\ClotureInvitation;
use App\Actions\Mandats\JournaliseMandat;
use App\Actions\Mandats\RetirerMandat;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PasserDirection
{
    public function __construct(private AutoriteDirection $autorite, private RetirerMandat $retirer, private JournaliseMandat $journal, private ClotureInvitation $cloture) {}

    /** Seule l'acceptation d'une invitation nominative vérifiée permet d'ouvrir la direction. */
    public function accepter(SchoolInvitation $invitation, User $compte): SchoolMembership
    {
        if (! DB::transactionLevel() || ! $invitation->isPending() || ! $compte->hasVerifiedEmail()
            || ($invitation->recipient_id && $invitation->recipient_id !== $compte->id)
            || strcasecmp($invitation->email, $compte->email) !== 0 || ! $this->autorite->toujoursValide($invitation)) {
            throw InvitationImpossible::nonAutorisee();
        }
        $directions = SchoolMembership::query()->direction($invitation->institution_id, $invitation->campus_id)->whereNull('revoked_at');
        $sortant = (clone $directions)->enCours()->lockForUpdate()->first();
        if (($sortant && ($sortant->id !== $invitation->predecessor_id || $sortant->user_id === $compte->id))
            || (clone $directions)->where('starts_at', '>', now())->exists()) {
            throw new InvitationImpossible('Une autre direction a pris ses fonctions. Réexaminer la désignation.');
        }
        $auteur = User::query()->findOrFail($invitation->invited_by);
        if ($sortant && ! $invitation->takes_office_at?->isFuture()) {
            $this->retirer->handle($sortant, RetirerMandat::PASSATION, $auteur);
        }
        // Un mandat plus ancien déjà échu ne doit pas empêcher un retour sur le même poste.
        foreach ($directions->where('ends_at', '<=', now())->lockForUpdate()->get() as $ancien) {
            $this->retirer->handle($ancien, RetirerMandat::FIN_PREVUE, $auteur);
        }
        $mandat = new SchoolMembership([
            'user_id' => $compte->id, 'role' => RoleEcole::Directeur, 'institution_id' => $invitation->institution_id, 'campus_id' => $invitation->campus_id,
            'status' => StatutMandat::Actif, 'granted_by' => $auteur->id, 'granted_at' => now(), 'status_changed_at' => now(),
        ]);
        $mandat->starts_at = $invitation->takes_office_at?->isFuture() ? $invitation->takes_office_at : now();
        $mandat->save();
        $this->journal->handle('accorde', $mandat, null, $auteur);

        return $mandat;
    }

    /** Les nominations proposées ou datées, pas encore effectives.
     * @return Builder<SchoolInvitation>
     */
    public static function aVenir(string $ecole, ?string $site): Builder
    {
        return SchoolInvitation::query()->where('institution_id', $ecole)->where('role', RoleEcole::Directeur)
            ->when($site, fn ($q) => $q->where('campus_id', $site))->whereNull('succession_cancelled_at')
            ->where(fn ($q) => $q->where('status', StatutInvitation::EnAttente)->orWhere('takes_office_at', '>', now()));
    }

    /** Une contestation ou un changement d'autorité annule les désignations à venir sur le seul périmètre touché. */
    public function geler(string $ecole, ?string $site, User $acteur): void
    {
        $invitations = self::aVenir($ecole, $site)->orderBy('id')->lockForUpdate()->get();
        foreach ($invitations as $invitation) {
            if ($invitation->status === StatutInvitation::EnAttente) {
                $this->cloture->annuler($invitation, $acteur, 'Autorité ou nomination à réexaminer.');
            }
            if ($invitation->membership_id && $invitation->takes_office_at?->isFuture()) {
                $this->retirer->handle(SchoolMembership::findOrFail($invitation->membership_id), 'Nomination gelée avant sa prise d’effet.', $acteur);
            }
            if ($invitation->predecessor_id && $invitation->takes_office_at?->isFuture()) {
                SchoolMembership::query()->whereKey($invitation->predecessor_id)->whereNull('revoked_at')
                    ->where('ends_at', $invitation->takes_office_at)->update(['ends_at' => null]);
            }
            $invitation->succession_cancelled_at = now();
            $invitation->save();
        }
    }
}
