<?php

namespace App\Actions\Formations;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\NiveauDePage;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PublierFormation
{
    public function __construct(
        private SuivreFormation $suivi,
        private ProposerFormation $proposer,
        private ContenuFormation $contenu,
        private ElementFormation $element,
        private VerifierRepresentationSite $representation,
        private NiveauDePage $niveaux,
    ) {}

    public function handle(User $acteur, string $siteId, string $id, int $revision): void
    {
        DB::transaction(function () use ($acteur, $siteId, $id, $revision): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->lockForUpdate()->findOrFail($siteId);
            $item = ProgramProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            abort_unless($item->publiablePar($agent), 403);
            // Double appui : rien à refaire, même si autre chose a paru depuis.
            if (in_array($item->status, [...ProgramProposal::A_VERIFIER, 'constatee'], true) && $item->published_by === $agent->id
                && $revision === $item->revision - 1) {
                return;
            }
            $item->exigerDecision($revision);
            DesaccordOuvert::exiger($site);
            $this->element->conflit($item)?->bloquerPublication();
            $this->suivi->origineActive($item);
            $item->decided_by ??= $agent->id;
            $item->decided_at ??= now();
            $this->diffuser($item, $site, $agent);
            $item->tracer($agent, 'publier');
        }, 3);
    }

    /**
     * Second geste du fondateur spécifiquement habilité (`publier_sans_compte`) : ce qu'il vient de relire, avec sa source,
     * paraît sans deuxième personne, tant que personne ne représente l'école. Un deuxième appui ne refait rien.
     */
    public function publierParFondateur(User $acteur, string $siteId, string $preuve): ProgramProposal
    {
        return DB::transaction(function () use ($acteur, $siteId, $preuve): ProgramProposal {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            abort_unless($agent->peutEnInterne('publier_sans_compte'), 403);
            $site = Campus::query()->publiques()->ouvert()->with('institution')->lockForUpdate()->findOrFail($siteId);
            $item = $this->proposer->saisir($agent, $site, $preuve, 'publication');
            if ($item->published_by !== null) {
                return $item;
            }
            DesaccordOuvert::exiger($site);
            $blocage = $this->representation->motifBlocage($site);
            if ($blocage !== null) {
                throw ValidationException::withMessages(['representation' => $blocage]);
            }
            $this->element->conflit($item)?->bloquer('Rien n’a été publié : refais ta modification.');

            $item->decided_by = $agent->id;
            $item->decided_at = now();
            $this->diffuser($item, $site, $agent);
            $item->tracer($agent, 'decider_publication_fondateur');

            DB::table('publication_decisions')->insert([
                'campus_id' => $site->id,
                'actor_id' => $agent->id,
                'action' => 'corriger_fondateur',
                'reason' => encrypt($item->evidence['provenance']['source_reference']),
                'private_snapshot' => encrypt([
                    'program_proposal_id' => $item->id,
                    'operation' => $item->operation,
                    'resume' => ElementFormation::resume($item),
                    'provenance' => $item->evidence['provenance'],
                ]),
                'version' => $site->page_version,
                'created_at' => $item->published_at,
            ]);

            return $item;
        }, 3);
    }

    /** Publication directe (mode autonome de l'école ou intervention admin) : applique immédiatement avec trace historique. */
    public function appliquerDirectement(ProgramProposal $item, Campus $site, User $agent, bool $estIntervention = false): void
    {
        $this->element->conflit($item)?->bloquer('Rien n’a été enregistré : recommencez votre modification.');
        $instant = now();
        $item->direct_publication = true;
        $item->decided_by = $agent->id;
        $item->decided_at = $instant;
        $this->diffuser($item, $site, $agent, constatee: true);
        $item->tracer($agent, $estIntervention ? 'publier_intervention' : 'publier_direct');
    }

    private function diffuser(ProgramProposal $item, Campus $site, User $agent, bool $constatee = false): void
    {
        // Le oui de l'école suit ce qu'elle a écrit ou confirmé, et tout simple retrait ; le reste attend un nouveau oui.
        $ouis = $item->parEcole() || $item->assistee() || $item->direct_publication || in_array($item->operation, ['retirer', 'retirer_groupe'], true)
            ? $this->niveaux->retenir($site) : collect();
        $formation = $this->appliquer($item, $site);
        $enLigne = [...ProgramProposal::A_VERIFIER, 'constatee'];
        $remplacees = ProgramProposal::query()->where('program_id', $formation->id)->whereKeyNot($item->id)->whereIn('status', $enLigne)->get()
            ->reject(fn (ProgramProposal $autre): bool => ElementFormation::encoreEnLigne($autre, $formation->fresh()));
        ProgramProposal::query()->whereKey($remplacees->modelKeys())->whereIn('status', $enLigne)
            ->update(['status' => 'remplacee', 'revision' => DB::raw('revision + 1')]);
        $site->page_version++;
        $site->save();
        $this->niveaux->prolonger($ouis, $item->membership_id);
        $instant = now();
        $item->program_id = $formation->id;
        $item->status = $constatee ? 'constatee' : 'diffusee';
        $item->published_by = $agent->id;
        $item->published_at = $instant;
        if ($constatee) {
            $item->observed_at = $instant;
        }
        $item->revision++;
        $item->save();
    }

    private function appliquer(ProgramProposal $item, Campus $site): CampusProgram
    {
        if ($item->operation === 'creer') {
            $apres = $item->payload['apres'];
            $this->contenu->verifierDoublon($site, $apres);
            $formation = new CampusProgram;
            $formation->campus_id = $site->id;
        } else {
            $formation = CampusProgram::query()->actifs()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($item->program_id);
            // Le constat relit cette même version : elle reprend ce qui a été publié ailleurs dans la formation.
            $item->payload = $this->element->recaler($item, $formation);
            $item->base_revision = $formation->revision;
            $apres = $item->payload['apres'];
            $formation->revision++;
        }

        if ($item->operation === 'retirer') {
            CampusFee::query()->where('campus_id', $site->id)->where('program_id', $formation->id)
                ->whereNull('retired_at')->update(['retired_at' => now()]);
            $formation->retired_at = now();
        } else {
            if ($site->cycles()->actifs()->where('cycle', $apres['cycle'])->sharedLock()->first() === null) {
                throw ValidationException::withMessages(['cycle' => 'Le niveau de cette formation n’est plus proposé sur ce site. Refuse cette demande ou demande une précision.']);
            }
            if ($item->operation === 'corriger') {
                $this->contenu->verifierFrais($formation, $apres);
            }
            ContenuFormation::poser($formation, $item->operation, $item->payload,
                $item->parEcole() ? 'ecole' : ContenuFormation::source($item->evidence['provenance'] ?? null));
        }
        $formation->save();

        return $formation;
    }
}
