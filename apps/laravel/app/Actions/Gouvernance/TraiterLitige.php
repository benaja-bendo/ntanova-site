<?php

namespace App\Actions\Gouvernance;

use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TraiterLitige
{
    public function __construct(private PasserDirection $direction) {}

    public function ouvrir(User $acteur, string $institution, ?string $site, string $motif, ?string $titre = null): GovernanceCase
    {
        return DB::transaction(function () use ($acteur, $institution, $site, $motif, $titre): GovernanceCase {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            $ecole = Institution::query()->lockForUpdate()->findOrFail($institution);
            // Tous les sites, dans l'ordre : aucune publication de cette école n'est en cours quand le désaccord s'écrit.
            $sites = Campus::query()->where('institution_id', $ecole->id)->orderBy('id')->lockForUpdate()->pluck('id');
            abort_unless($site === null || $sites->contains($site), 404);
            abort_unless($titre ? SchoolOwnership::query()->enExercice()->concerne($ecole->id, $site)->where('user_id', $acteur->id)->whereKey($titre)->exists() : $acteur->peutEnInterne('acces'), 403);
            $ouvert = GovernanceCase::query()->where('institution_id', $ecole->id)->where('campus_id', $site)->whereNull('closed_at')->first();
            if ($ouvert) {
                return $ouvert;
            }
            $cas = new GovernanceCase;
            $cas->institution_id = $ecole->id;
            $cas->campus_id = $site;
            $cas->opened_by = $acteur->id;
            $cas->reason = $motif;
            $cas->save();
            $this->direction->geler($ecole->id, $site, $acteur);
            activity('gouvernance')->performedOn($cas)->causedBy($acteur)->event('litige')->log('Nomination gelée');

            return $cas;
        }, 3);
    }

    public function clore(User $agent, string $institution, string $id, string $motif): void
    {
        DB::transaction(function () use ($agent, $institution, $id, $motif): void {
            $agent = User::query()->sharedLock()->findOrFail($agent->id);
            $ecole = Institution::query()->lockForUpdate()->findOrFail($institution);
            $cas = GovernanceCase::query()->where('institution_id', $ecole->id)->whereNull('closed_at')->lockForUpdate()->findOrFail($id);
            // Un désaccord sur toute l'école concerne aussi le promoteur d'un seul de ses sites.
            $titres = SchoolOwnership::query()->where('institution_id', $ecole->id)->whereNull('revoked_at')
                ->when($cas->campus_id, fn ($q) => $q->where(fn ($portee) => $portee->whereNull('campus_id')->orWhere('campus_id', $cas->campus_id)));
            abort_unless($agent->peutEnInterne('acces') && ! $titres->where('user_id', $agent->id)->exists(), 403);
            $cas->closed_by = $agent->id;
            $cas->decision = $motif;
            $cas->closed_at = now();
            $cas->save();
            activity('gouvernance')->performedOn($cas)->causedBy($agent)->event('resolution')->log('Examen du litige terminé');
        }, 3);
    }
}
