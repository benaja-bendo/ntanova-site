<?php

namespace App\Actions\Mandats;

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\MandatImpossible;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\InterventionAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GererEquipe
{
    public function __construct(private SuspendreMandat $suspendre, private RetablirMandat $retablir, private RetirerMandat $retirer) {}

    public function handle(User $acteur, string $id, string $cible, string $geste, int $version, string $motif): void
    {
        DB::transaction(function () use ($acteur, $id, $cible, $geste, $version, $motif): void {
            $direction = ($intervention = InterventionAdmin::parIdPour($acteur, $id))
                ? InterventionAdmin::mandatVirtuel($intervention)
                : SchoolMembership::query()->disponibles($acteur)->where('role', RoleEcole::Directeur)->sharedLock()->findOrFail($id);
            $membre = SchoolMembership::query()->equipe($direction)->lockForUpdate()->findOrFail($cible);
            abort_if($membre->revision !== $version || $membre->revoked_at || ($membre->ends_at && ! $membre->ends_at->isFuture()), 409);
            try {
                match (true) {
                    $geste === 'suspendre' && $membre->status === StatutMandat::Actif => $this->suspendre->handle($membre, $motif, $acteur),
                    $geste === 'retablir' && $membre->status === StatutMandat::Suspendu => $this->retablir->handle($membre, $acteur),
                    $geste === 'retirer' => $this->retirer->handle($membre, $motif, $acteur),
                    default => abort(409),
                };
            } catch (MandatImpossible $e) {
                throw ValidationException::withMessages(['motif' => $e->getMessage()]);
            }
            if ($geste === 'retablir') {
                activity('equipe')->performedOn($membre)->causedBy($acteur)->event('motif_retablissement')
                    ->withProperties(['motif' => $motif, 'mandat' => $direction->id])->log('Rétablissement motivé');
            }
        }, 3);
    }
}
