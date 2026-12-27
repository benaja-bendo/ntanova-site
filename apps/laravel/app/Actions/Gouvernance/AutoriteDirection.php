<?php

namespace App\Actions\Gouvernance;

use App\Actions\Scolarite\CloreInvitationsScolaires;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\DatesScolaires;

/** Le verrou de l'établissement sérialise vérifications, litiges et nominations. */
class AutoriteDirection
{
    public function __construct(private CloreInvitationsScolaires $scolarite) {}

    /** @param array<string,mixed> $choix */
    public function preparer(SchoolInvitation $invitation, array $choix): void
    {
        $ecole = Institution::query()->lockForUpdate()->findOrFail($invitation->institution_id);
        $site = $invitation->campus_id;
        $invitation->ownership_id = $choix['titre'] ?? null;
        $invitation->predecessor_id = $choix['sortant'] ?? null;
        $invitation->takes_office_at = $choix['effet'] ?? null;
        if ($invitation->takes_office_at && ! $invitation->takes_office_at->isFuture()) {
            throw new InvitationImpossible('Choisissez une date future ou une passation à l’acceptation.');
        }
        [$mode,$empreinte] = $this->pouvoir($invitation, $ecole);
        if (in_array($mode, ['public', 'collectif'], true) && ($choix['accord'] ?? null) !== $mode) {
            throw new InvitationImpossible('Vérifier la décision de l’autorité publique ou l’accord des promoteurs dans Gouvernance.');
        }
        $invitation->authority = $mode;
        $invitation->authority_snapshot = $empreinte;
        // Une relève expirée sans réponse ne bloque pas la suivante : son départ daté se défait, puis la nouvelle date, s'il y en a une, s'écrit.
        SchoolInvitation::query()->relevesExpirees($ecole->id)->where('campus_id', $site)->orderBy('id')->lockForUpdate()->get()
            ->each(fn (SchoolInvitation $echue) => $this->rendreLePoste($echue));
        $directions = SchoolMembership::query()->direction($ecole->id, $site)->whereNull('revoked_at');
        $sortant = (clone $directions)->enCours()->lockForUpdate()->first();
        if ($sortant?->id !== $invitation->predecessor_id || $sortant?->ends_at !== null || $directions->where('starts_at', '>', now())->exists()) {
            throw new InvitationImpossible('Vérifiez le titulaire et la passation en cours dans Gouvernance.');
        }
        if ($sortant && strcasecmp($sortant->user->email, $invitation->email) === 0) {
            throw new InvitationImpossible('La personne désignée occupe déjà ce poste.');
        }
        if (SchoolInvitation::query()->pending()->where('role', RoleEcole::Directeur)->where('institution_id', $ecole->id)->where('campus_id', $site)->exists()) {
            throw InvitationImpossible::directionDejaInvitee();
        }
        if ($sortant && $invitation->takes_office_at) {
            $sortant->ends_at = $invitation->takes_office_at;
            $sortant->revision++;
            $sortant->save();
            // Ses invitations en attente expirent avec son mandat : aucun retrait ne viendra les annuler à cette heure.
            SchoolInvitation::query()->pending()->where('inviter_membership_id', $sortant->id)
                ->where('expires_at', '>', $invitation->takes_office_at)->update(['expires_at' => $invitation->takes_office_at]);
            $this->scolarite->bornerAuDepart($sortant, $invitation->takes_office_at);
        }
    }

    /**
     * Défait ce que `preparer()` a daté : la nomination n'aura pas lieu, la direction en place garde son poste. Une fin fixée pour une autre raison,
     * ou déjà arrivée, reste. À appeler dans une transaction, sur une invitation verrouillée ; sans effet si c'est déjà fait.
     */
    public function rendreLePoste(SchoolInvitation $invitation): void
    {
        if ($invitation->role !== RoleEcole::Directeur || $invitation->succession_cancelled_at) {
            return;
        }
        if ($invitation->predecessor_id && $invitation->takes_office_at?->isFuture()) {
            Institution::query()->lockForUpdate()->find($invitation->institution_id);
            SchoolMembership::query()->whereKey($invitation->predecessor_id)->whereNull('revoked_at')
                ->where('ends_at', $invitation->takes_office_at)->update(['ends_at' => null]);
        }
        $invitation->succession_cancelled_at = now();
        $invitation->save();
    }

    public function toujoursValide(SchoolInvitation $invitation): bool
    {
        $ecole = Institution::query()->lockForUpdate()->find($invitation->institution_id);
        if (! $ecole || $invitation->succession_cancelled_at || $invitation->role !== RoleEcole::Directeur) {
            return false;
        }
        try {
            [$mode,$empreinte] = $this->pouvoir($invitation, $ecole);
        } catch (InvitationImpossible) {
            return false;
        }
        if ($invitation->authority_snapshot) {
            return $mode === $invitation->authority && hash_equals($invitation->authority_snapshot, $empreinte);
        }

        // Les invitations vérifiées antérieures n'attestent aucun accord de promoteur.
        return $mode === 'absence' && ! $invitation->predecessor_id && ! $invitation->ownership_id;
    }

    /** @return array{string,string} */
    private function pouvoir(SchoolInvitation $invitation, Institution $ecole): array
    {
        $acteur = User::query()->sharedLock()->find($invitation->invited_by);
        $site = $invitation->campus_id;
        if (! $acteur || ! $acteur->hasVerifiedEmail() || strcasecmp($acteur->email, $invitation->email) === 0
            || ! $invitation->verified_on || $invitation->verified_on->toDateString() > DatesScolaires::aujourdhui() || ! $invitation->verification_channel || blank($invitation->verification_note)
            || ($site && ! Campus::query()->ouvert()->where('institution_id', $ecole->id)->whereKey($site)->exists())) {
            throw InvitationImpossible::nonAutorisee();
        }
        if (GovernanceCase::query()->where('institution_id', $ecole->id)->whereNull('closed_at')
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhere('campus_id', $site))->exists()) {
            throw new InvitationImpossible('La nomination est gelée. Le dossier de désaccord doit être examiné.');
        }
        $titres = SchoolOwnership::query()->concerne($ecole->id, $site)->orderBy('id')->get();
        if ($titres->contains(fn ($titre) => ! $titre->accepted_at)) {
            throw new InvitationImpossible('Une vérification de promoteur attend encore sa confirmation.');
        }
        $mode = match (true) {
            $ecole->kind === 'publique' => 'public',
            $titres->pluck('user_id')->unique()->count() > 1 => 'collectif',
            $titres->isNotEmpty() => 'promoteur',
            default => 'absence',
        };
        if ($mode === 'promoteur') {
            if (! $invitation->ownership_id || ! $titres->contains(fn ($titre) => $titre->id === $invitation->ownership_id && $titre->user_id === $acteur->id)) {
                throw new InvitationImpossible('Cette nomination relève du promoteur vérifié.');
            }
        } elseif ($invitation->ownership_id || ! $acteur->peutEnInterne('acces') || $titres->contains('user_id', $acteur->id)) {
            throw InvitationImpossible::nonAutorisee();
        }

        return [$mode, hash('sha256', json_encode([$mode, $ecole->id, $site, $titres->modelKeys()], JSON_THROW_ON_ERROR))];
    }
}
