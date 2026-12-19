<?php

namespace App\Actions\Gouvernance;

use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TraiterPropriete
{
    public function __construct(private PasserDirection $direction) {}

    /** @param array<string,mixed> $champs */
    public function verifier(User $agent, string $institution, array $champs): SchoolOwnership
    {
        return DB::transaction(function () use ($agent, $institution, $champs): SchoolOwnership {
            $agent = User::query()->sharedLock()->findOrFail($agent->id);
            abort_unless($agent->peutEnInterne('acces'), 403);
            $ecole = Institution::query()->lockForUpdate()->findOrFail($institution);
            $site = $champs['site'] ?? null;
            if ($site) {
                Campus::query()->where('institution_id', $ecole->id)->lockForUpdate()->findOrFail($site);
            }
            if ($ecole->kind === 'publique') {
                throw ValidationException::withMessages(['site' => 'Une école publique relève de l’autorité compétente.']);
            }
            $personne = User::query()->whereNotNull('email_verified_at')->whereRaw('lower(email) = ?', [Str::lower($champs['email'])])->sharedLock()->first();
            if (! $personne || $personne->id === $agent->id || ! ($champs['confirmation'] ?? false) ||
                SchoolOwnership::query()->where('institution_id', $ecole->id)->where('campus_id', $site)->where('user_id', $personne->id)->whereNull('revoked_at')->exists()) {
                throw ValidationException::withMessages(['email' => 'Vérifiez le compte confirmé, la portée et l’indépendance du contrôle.']);
            }
            $this->direction->geler($ecole->id, $site, $agent);
            $titre = new SchoolOwnership;
            $titre->institution_id = $ecole->id;
            $titre->campus_id = $site;
            $titre->user_id = $personne->id;
            $titre->verified_by = $agent->id;
            $titre->verification_channel = $champs['canal'];
            $titre->verified_on = $champs['date'];
            $titre->evidence = $champs['note'];
            $titre->save();
            activity('gouvernance')->performedOn($titre)->causedBy($agent)->event('titre_verifie')->log('Qualité de promoteur vérifiée');

            return $titre;
        }, 3);
    }

    public function confirmer(User $compte, string $id): void
    {
        DB::transaction(function () use ($compte, $id): void {
            $titre = SchoolOwnership::query()->where('user_id', $compte->id)->whereHas('institution')->whereNull('revoked_at')->lockForUpdate()->findOrFail($id);
            if (! $titre->accepted_at) {
                $titre->accepted_at = now();
                $titre->save();
                activity('gouvernance')->performedOn($titre)->causedBy($compte)->event('titre_confirme')->log('Fonction acceptée');
            }
        });
    }

    public function terminer(User $agent, string $institution, string $id, string $motif): void
    {
        DB::transaction(function () use ($agent, $institution, $id, $motif): void {
            $agent = User::query()->sharedLock()->findOrFail($agent->id);
            abort_unless($agent->peutEnInterne('acces'), 403);
            $ecole = Institution::query()->lockForUpdate()->findOrFail($institution);
            $titre = SchoolOwnership::query()->where('institution_id', $ecole->id)->whereNull('revoked_at')->lockForUpdate()->findOrFail($id);
            abort_if($agent->id === $titre->user_id || blank($motif), 403);
            $this->direction->geler($ecole->id, $titre->campus_id, $agent);
            $titre->revoked_at = now();
            $titre->revoked_by = $agent->id;
            $titre->revocation_reason = $motif;
            $titre->save();
            activity('gouvernance')->performedOn($titre)->causedBy($agent)->event('titre_termine')->log('Fin de la qualité de promoteur');
        }, 3);
    }
}
