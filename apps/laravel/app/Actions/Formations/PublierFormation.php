<?php

namespace App\Actions\Formations;

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublierFormation
{
    public function __construct(private SuivreFormation $suivi, private ContenuFormation $contenu) {}

    public function handle(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->lockForUpdate()->findOrFail($siteId);
            $item = ProgramProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_if($item->participe($agent), 403);
            if (in_array($item->status, [...ProgramProposal::A_VERIFIER, 'constatee'], true) && $item->published_by === $agent->id
                && $site->page_version === $item->base_version + 1 && $revision === $item->revision - 1) {
                return;
            }
            abort_unless($item->status === 'acceptee' && $item->decided_by && $item->decided_at && $item->revision === $revision
                && $site->page_version === $item->base_version, 409);
            $this->suivi->origineActive($item);
            if (PageProposal::query()->where('campus_id', $site->id)
                ->whereIn('status', ['envoyee', 'precision', 'acceptee'])->exists()) {
                throw ValidationException::withMessages(['version' => 'Une modification des horaires du site est en attente de décision. Terminez son traitement avant de modifier cette page.']);
            }
            $formation = $this->appliquer($item, $site);
            ProgramProposal::query()->where('program_id', $formation->id)->whereKeyNot($item->id)
                ->whereIn('status', [...ProgramProposal::A_VERIFIER, 'constatee'])
                ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
            $site->page_version++;
            $site->save();
            $item->program_id = $formation->id;
            $item->status = 'diffusee';
            $item->published_by = $agent->id;
            $item->published_at = now();
            $item->revision++;
            $item->save();
            $item->tracer($agent, 'publier');
        }, 3);
    }

    private function appliquer(ProgramProposal $item, Campus $site): CampusProgram
    {
        $apres = $item->payload['apres'];
        if ($item->operation === 'creer') {
            if ($site->programs()->actifs()->where('cycle', $apres['cycle'])->whereRaw('lower(title) = lower(?)', [$apres['title']])
                ->where('diploma', $apres['diploma'])->exists()) {
                throw ValidationException::withMessages(['titre' => 'Une formation avec ce nom, ce niveau et ce diplôme existe déjà. Vérifiez le catalogue.']);
            }
            $formation = new CampusProgram;
            $formation->campus_id = $site->id;
        } else {
            $formation = CampusProgram::query()->actifs()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($item->program_id);
            abort_unless($formation->revision === $item->base_revision && ContenuFormation::edition($formation) == $item->payload['avant'], 409);
            $formation->revision++;
        }

        if ($item->operation === 'retirer') {
            CampusFee::query()->where('campus_id', $site->id)->where('program_id', $formation->id)
                ->whereNull('retired_at')->update(['retired_at' => now()]);
            $formation->retired_at = now();
        } else {
            abort_unless($site->cycles()->actifs()->where('cycle', $apres['cycle'])->sharedLock()->first() !== null, 409);
            if ($item->operation === 'corriger') {
                $this->contenu->verifierFrais($formation, $apres);
            }
            $formation->fill($apres);
            $formation->source = $item->membership_id ? 'ecole' : 'assistee';
        }
        $formation->save();

        return $formation;
    }
}
