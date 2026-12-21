<?php

namespace App\Actions\Rubriques;

use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublierRubrique
{
    public function __construct(private SuivreRubrique $suivi, private ContenuRubrique $contenu) {}

    public function handle(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->lockForUpdate()->findOrFail($siteId);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_if($item->participe($agent), 403);

            if ($item->status === 'diffusee' && $item->published_by === $agent->id
                && $site->page_version === $item->base_version + 1 && $revision === $item->revision - 1) {
                return;
            }

            abort_unless(
                $item->status === 'acceptee' && $item->decided_by && $item->decided_at
                && $item->revision === $revision && $site->page_version === $item->base_version,
                409,
            );
            $this->suivi->origineActive($item);
            if (PageProposal::query()->ouvertes()->where('campus_id', $site->id)->exists()) {
                throw ValidationException::withMessages(['version' => 'Une modification des horaires du site est en cours. Terminez son traitement avant de modifier cette page.']);
            }

            $this->contenu->appliquer($item, $site, $agent);
            $site->page_version++;
            $site->save();

            $item->status = 'diffusee';
            $item->published_by = $agent->id;
            $item->published_at = now();
            $item->revision++;
            $item->save();
            $item->tracer($agent, 'publier');
        }, 3);
    }
}
