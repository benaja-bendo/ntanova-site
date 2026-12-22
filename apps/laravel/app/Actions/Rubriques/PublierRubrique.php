<?php

namespace App\Actions\Rubriques;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublierRubrique
{
    public function __construct(
        private SuivreRubrique $suivi,
        private ContenuRubrique $contenu,
        private VerifierRepresentationSite $representation = new VerifierRepresentationSite,
    ) {}

    public function handle(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->lockForUpdate()->findOrFail($siteId);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_if($item->participe($agent), 403);

            if (in_array($item->status, [...CampusSectionProposal::A_VERIFIER, 'constatee'], true) && $item->published_by === $agent->id
                && $site->page_version === $item->base_version + 1 && $revision === $item->revision - 1) {
                return;
            }

            abort_unless(
                $item->status === 'acceptee' && $item->decided_by && $item->decided_at
                && $item->revision === $revision && $site->page_version === $item->base_version,
                409,
            );
            $this->suivi->origineActive($item);
            if ($item->section === 'enseignement' && PageProposal::query()->where('campus_id', $site->id)
                ->whereIn('status', ['envoyee', 'precision', 'acceptee'])->exists()) {
                throw ValidationException::withMessages(['version' => 'Une modification des horaires du site est en attente de décision. Terminez son traitement avant de modifier l’enseignement.']);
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

    /**
     * Second geste D1 : le fondateur spécifiquement habilité (`publier_sans_compte`) décide et publie
     * sa propre correction documentée sur une école publiée sans représentation vérifiée ni ambiguë.
     */
    public function publierParFondateur(User $acteur, string $siteId, string $id, int $revision, string $motif): void
    {
        $motifPropre = trim($motif);
        if (mb_strlen($motifPropre) < 3) {
            throw ValidationException::withMessages(['motif' => 'Précisez le motif de cette publication fondateur (3 caractères au moins).']);
        }

        DB::transaction(function () use ($acteur, $siteId, $id, $revision, $motifPropre): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier_sans_compte'), 403);

            $site = Campus::query()->active()->with('institution')->lockForUpdate()->findOrFail($siteId);
            abort_unless($site->publication === Publication::Publiee && $site->public_number !== null, 409);

            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);

            // Idempotence sur double appui du second geste déjà appliqué.
            if ($item->founder_exception
                && in_array($item->status, [...CampusSectionProposal::A_VERIFIER, 'constatee'], true)
                && $item->published_by === $agent->id
                && $site->page_version === $item->base_version + 1
                && $revision === $item->revision - 1) {
                return;
            }

            // D1 interdit toute application sur une proposition venant d'une école mandatée ou sur des rubriques sensibles sans accord.
            abort_unless(
                $item->membership_id === null
                && $item->confirmed_by === null
                && $item->author_id === $agent->id
                && in_array($item->section, PublierBrouillon::RUBRIQUES_ADMISSIBLES, true),
                403,
            );

            abort_unless(
                $item->status === 'envoyee'
                && $item->revision === $revision
                && $site->page_version === $item->base_version,
                409,
            );

            $blocage = $this->representation->motifBlocage($site);
            if ($blocage !== null) {
                throw ValidationException::withMessages(['representation' => $blocage]);
            }

            $this->contenu->appliquer($item, $site, $agent);
            $site->page_version++;
            $site->save();

            $instant = now();
            $item->founder_exception = true;
            $item->decided_by = $agent->id;
            $item->decided_at = $instant;
            $item->published_by = $agent->id;
            $item->published_at = $instant;
            $item->status = 'diffusee';
            $item->revision++;
            $item->save();
            $item->tracer($agent, 'decider_publication_fondateur');

            DB::table('publication_decisions')->insert([
                'campus_id' => $site->id,
                'actor_id' => $agent->id,
                'action' => 'corriger_fondateur',
                'reason' => encrypt($motifPropre),
                'private_snapshot' => encrypt([
                    'section_proposal_id' => $item->id,
                    'section' => $item->section,
                    'operation' => $item->operation,
                    'resume' => ContenuRubrique::resume($item),
                ]),
                'version' => $site->page_version,
                'created_at' => $instant,
            ]);
        }, 3);
    }
}
