<?php

namespace App\Actions\Mandats;

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\Campus;
use App\Models\Institution;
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
    ): SchoolMembership {
        if ($role === RoleEcole::GestionnaireDePage && $site === null) {
            throw MandatImpossible::gestionnaireSansSite();
        }

        if ($site !== null && $site->institution_id !== $institution->getKey()) {
            throw MandatImpossible::siteHorsEtablissement();
        }

        return DB::transaction(function () use ($beneficiaire, $role, $institution, $site, $auteur): SchoolMembership {
            // Le verrou du compte met en file deux octrois concurrents pour la même personne.
            User::query()->whereKey($beneficiaire->getKey())->lockForUpdate()->firstOrFail();

            if (! Institution::query()->whereKey($institution->getKey())->sharedLock()->exists()) {
                throw MandatImpossible::etablissementSupprime();
            }

            if ($site !== null && ! Campus::query()->active()->whereKey($site->getKey())->sharedLock()->exists()) {
                throw MandatImpossible::siteInactif();
            }

            if ($role === RoleEcole::Directeur) {
                throw new MandatImpossible('Une direction exige une nomination vérifiée et une invitation acceptée.');
            }

            $existant = SchoolMembership::query()
                ->where('user_id', $beneficiaire->getKey())
                ->where('institution_id', $institution->getKey())
                ->where('campus_id', $site?->getKey())
                ->where('role', $role->value)
                ->whereIn('status', [StatutMandat::Actif->value, StatutMandat::Suspendu->value])
                ->first();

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
            $mandat->save();

            $this->journal->handle('accorde', $mandat, null, $auteur);

            return $mandat;
        });
    }
}
