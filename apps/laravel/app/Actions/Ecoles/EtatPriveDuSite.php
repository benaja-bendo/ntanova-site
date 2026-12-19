<?php

namespace App\Actions\Ecoles;

use App\Models\Campus;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class EtatPriveDuSite
{
    public function handle(User $agent, string $institution, string $id, string $initial, string $statut, string $motif): void
    {
        DB::transaction(function () use ($agent, $institution, $id, $initial, $statut, $motif): void {
            $agent = User::query()->sharedLock()->findOrFail($agent->id);
            abort_unless($agent->peutEnInterne('acces'), 403);
            $site = Campus::query()->whereHas('institution')->where('institution_id', $institution)->lockForUpdate()->findOrFail($id);
            abort_unless($site->private_status === $initial && $initial !== $statut, 409);
            abort_unless(in_array($statut, ['ouvert', 'suspendu'], true) && filled($motif), 422);
            $site->private_status = $statut;
            $site->save();
            activity('acces_prive')->performedOn($site)->causedBy($agent)->event($statut)
                ->withProperties(['avant' => $initial, 'apres' => $statut, 'motif_chiffre' => encrypt($motif)])->log('État de l’espace privé du site');
        });
    }
}
