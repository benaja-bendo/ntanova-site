<?php

namespace App\Actions\Rubriques;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\NiveauDePage;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublierRubrique
{
    public function __construct(
        private SuivreRubrique $suivi,
        private ContenuRubrique $contenu,
        private ElementRubrique $element,
        private NiveauDePage $niveaux,
        private VerifierRepresentationSite $representation = new VerifierRepresentationSite,
    ) {}

    public function handle(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->lockForUpdate()->findOrFail($siteId);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_unless($item->publiablePar($agent), 403);

            if ($this->doubleAppui($item, $agent, $revision)) {
                return;
            }
            $item->exigerDecision($revision);

            $this->element->verrouillerCommun($item, $site);
            $this->element->conflit($item, $site)?->bloquer();
            $this->suivi->origineActive($item);

            $this->changer($item, $site, $agent);

            $item->status = 'diffusee';
            $item->decided_by ??= $agent->id;
            $item->decided_at ??= now();
            $item->published_by = $agent->id;
            $item->published_at = now();
            $item->revision++;
            $this->element->noterPublication($item, $site);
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
            throw ValidationException::withMessages(['motif' => 'Précise pourquoi tu publies (3 caractères au moins).']);
        }

        DB::transaction(function () use ($acteur, $siteId, $id, $revision, $motifPropre): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier_sans_compte'), 403);

            $site = Campus::query()->active()->with('institution')->lockForUpdate()->findOrFail($siteId);
            abort_unless($site->publication === Publication::Publiee && $site->public_number !== null, 409);

            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);

            if ($item->founder_exception && $this->doubleAppui($item, $agent, $revision)) {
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

            if ($item->status !== 'envoyee' || $item->revision !== $revision) {
                ConflitElement::dejaTraitee($item->etat());
            }

            $this->element->verrouillerCommun($item, $site);
            $this->element->conflit($item, $site)?->bloquer(ConflitElement::A_REPRENDRE);

            $blocage = $this->representation->motifBlocage($site);
            if ($blocage !== null) {
                throw ValidationException::withMessages(['representation' => $blocage]);
            }

            $this->changer($item, $site, $agent);

            $instant = now();
            $item->founder_exception = true;
            $item->decided_by = $agent->id;
            $item->decided_at = $instant;
            $item->published_by = $agent->id;
            $item->published_at = $instant;
            $item->status = 'diffusee';
            $item->revision++;
            $this->element->noterPublication($item, $site);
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

    /**
     * Le oui de l'école suit ce qu'elle a écrit ou confirmé, tout simple retrait et une nouvelle date de visite : le reste, elle l'avait relu.
     * Ce que NTanova ajoute ou modifie seule attend un nouveau oui.
     */
    private function changer(CampusSectionProposal $item, Campus $site, User $agent): void
    {
        $ouis = $item->parEcole() || $item->assistee() || $item->operation === 'retirer' || $this->element->visiteSeule($item, $site)
            ? $this->niveaux->retenir($site, $this->element->estCommun($item)) : collect();
        $this->contenu->appliquer($item, $site, $agent);
        $site->page_version++;
        $site->save();
        $this->niveaux->prolonger($ouis, $item->membership_id);
    }

    /** Le même agent renvoie la publication qu'il vient de faire : rien à refaire, même si autre chose a paru depuis. */
    private function doubleAppui(CampusSectionProposal $item, User $agent, int $revision): bool
    {
        return in_array($item->status, [...CampusSectionProposal::A_VERIFIER, 'constatee'], true)
            && $item->published_by === $agent->id && $revision === $item->revision - 1;
    }
}
