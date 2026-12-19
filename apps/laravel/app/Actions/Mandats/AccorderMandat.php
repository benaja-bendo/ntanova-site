<?php

namespace App\Actions\Mandats;

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccorderMandat
{
    public function __construct(private JournaliseMandat $journal) {}

    /**
     * Accorde un mandat. Rejouer le geste renvoie le mandat actif déjà accordé, sans nouvelle entrée de journal.
     * Un site vide désigne tout l'établissement ; l'auteur nul désigne la console.
     *
     * @throws MandatImpossible
     */
    public function handle(
        User $beneficiaire,
        RoleEcole $role,
        Institution $institution,
        ?Campus $site = null,
        ?User $auteur = null,
        ?SchoolInvitation $invitation = null,
    ): SchoolMembership {
        if ($role === RoleEcole::GestionnaireDePage && $site === null) {
            throw MandatImpossible::gestionnaireSansSite();
        }

        if ($site !== null && $site->institution_id !== $institution->getKey()) {
            throw MandatImpossible::siteHorsEtablissement();
        }

        return DB::transaction(function () use ($beneficiaire, $role, $institution, $site, $auteur, $invitation): SchoolMembership {
            // Le verrou du compte met en file deux octrois concurrents pour la même personne.
            User::query()->whereKey($beneficiaire->getKey())->lockForUpdate()->firstOrFail();

            if (! Institution::query()->whereKey($institution->getKey())->sharedLock()->exists()) {
                throw MandatImpossible::etablissementSupprime();
            }

            if ($site !== null && ! Campus::query()->when($role === RoleEcole::Personnel, fn ($q) => $q->ouvert(), fn ($q) => $q->active())->whereKey($site->getKey())->where('institution_id', $institution->id)->sharedLock()->exists()) {
                throw MandatImpossible::siteInactif();
            }

            if ($role === RoleEcole::Directeur) {
                throw new MandatImpossible('Une direction exige une nomination vérifiée et une invitation acceptée.');
            }

            if ($role === RoleEcole::Personnel && (! $invitation?->school_function_id || $invitation->role !== $role
                || $invitation->campus_id !== $site?->id || ! $invitation->isPending() || $invitation->invited_by !== $auteur?->id
                || ($invitation->recipient_id && $invitation->recipient_id !== $beneficiaire->id) || strcasecmp($invitation->email, $beneficiaire->email) !== 0)) {
                throw new MandatImpossible('Une fonction locale exige une invitation valide.');
            }
            $existant = SchoolMembership::query()
                ->where('user_id', $beneficiaire->getKey())
                ->where('institution_id', $institution->getKey())
                ->where('campus_id', $site?->getKey())
                ->where('role', $role->value)
                ->where('school_function_id', $invitation?->school_function_id)
                ->whereIn('status', [StatutMandat::Actif->value, StatutMandat::Suspendu->value])
                ->first();

            if ($existant && $existant->ends_at && ! $existant->ends_at->isFuture()) {
                app(RetirerMandat::class)->handle($existant, 'Échéance de la précédente attribution.', $auteur);
                $existant = null;
            }
            if ($existant && $role === RoleEcole::Personnel) {
                throw new MandatImpossible('Cette fonction est déjà attribuée ou suspendue sur ce site.');
            }
            if ($existant !== null) {
                return $existant->status === StatutMandat::Actif ? $existant : throw MandatImpossible::dejaSuspendu();
            }

            $mandat = new SchoolMembership([
                'user_id' => $beneficiaire->getKey(),
                'institution_id' => $institution->getKey(),
                'campus_id' => $site?->getKey(),
                'role' => $role,
                'status' => StatutMandat::Actif,
                'granted_by' => $auteur?->getKey(),
                'granted_at' => now(),
                'status_changed_at' => now(),
            ]);
            $mandat->school_function_id = $invitation?->school_function_id;
            $mandat->starts_at = $invitation?->access_starts_at;
            $mandat->ends_at = $invitation?->access_ends_at;
            $mandat->save();

            $this->journal->handle('accorde', $mandat, null, $auteur);

            return $mandat;
        });
    }
}
