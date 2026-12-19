<?php

namespace App\Actions\Pages;

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ChangerPublication
{
    public function handle(User $acteur, string $id, int $version, string $motif, bool $retirer): void
    {
        DB::transaction(function () use ($acteur, $id, $version, $motif, $retirer): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            abort_unless($acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->whereHas('institution')->lockForUpdate()->findOrFail($id);
            abort_unless($site->page_version === $version && $retirer === ($site->publication !== Publication::Retiree), 409);
            abort_if(blank($motif), 422);
            $site->publication = $retirer ? Publication::Retiree : Publication::Brouillon;
            $site->retired_at = $retirer ? now() : null;
            $site->shifts = [];
            $site->page_version++;
            $site->save();
            PageProposal::query()->where('campus_id', $id)->whereIn('status', [...PageProposal::OUVERTES, 'constatee'])
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);

            foreach (PublicationAgreement::query()->where('campus_id', $id)->whereNull('closed_at')->orderBy('id')->lockForUpdate()->get() as $accord) {
                $accord->clore($acteur, 'retire', 'La fiche a été retirée. Un nouvel accord est nécessaire.');
            }

            $action = $retirer ? 'retirer' : 'rouvrir';
            DB::table('publication_decisions')->insert([
                'campus_id' => $id, 'actor_id' => $acteur->id, 'action' => $action, 'reason' => encrypt($motif), 'version' => $site->page_version, 'created_at' => now(),
            ]);
            activity('page')->performedOn($site)->causedBy($acteur)->event($action)->withProperties(['version' => $site->page_version])->log('Visibilité de la fiche');
        });
    }
}
