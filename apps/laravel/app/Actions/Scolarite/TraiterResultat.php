<?php

namespace App\Actions\Scolarite;

use App\Models\AcademicResult;
use App\Models\Enrollment;
use App\Models\ResultCorrection;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TraiterResultat
{
    public function __construct(private CadreDuCours $cadre) {}

    /** @param array<string,mixed> $champs */
    public function handle(User $acteur, string $affectation, string $id, array $champs): AcademicResult
    {
        return DB::transaction(function () use ($acteur, $affectation, $id, $champs): AcademicResult {
            $geste = $champs['geste'];
            $droit = match ($geste) {
                'saisir','publier','corriger' => $geste,
                'effacer' => 'saisir',
                'retirer' => 'corriger',
                'accepter','refuser' => 'valider',
                default => abort(422),
            };
            [$cours,$inscription] = $this->cadre->verifier($acteur, $affectation, $id, $droit);
            $resultat = AcademicResult::query()->enVigueur()->where('enrollment_id', $id)->where('academic_group_id', $cours->academic_group_id)->where('subject', $cours->subject)->lockForUpdate()->first();
            abort_unless(($resultat->revision ?? 0) === (int) $champs['revision'], 409);
            if ($geste === 'saisir') {
                return $this->brouillon($acteur, $cours, $inscription, $resultat, (int) $champs['note']);
            }
            abort_unless($resultat !== null, 409);
            if ($geste === 'effacer') {
                return $this->effacer($acteur, $cours, $resultat);
            }
            $correction = null;
            if ($geste === 'publier') {
                abort_if($resultat->published_at !== null, 409);
                // Un lien d'intérêt établi après la saisie fait obstacle à sa communication.
                abort_unless($this->cadre->liste($resultat->auteur, $resultat->auteur->user)->whereKey($id)->exists(), 409);
                $resultat->published_at = now();
                $resultat->publisher_assignment_id = $cours->id;
            } else {
                abort_if(! $resultat->published_at, 409);
                $correction = in_array($geste, ['corriger', 'retirer'], true)
                    ? $this->proposer($acteur, $cours, $resultat, $geste === 'corriger' ? (int) $champs['note'] : null, $champs['motif'])
                    : $this->decider($acteur, $cours, $resultat, $champs['correction'], $geste === 'accepter');
            }
            $resultat->revision++;
            $resultat->save();
            $resultat->tracer($acteur, $cours, ($correction?->retrait() && $geste !== 'retirer' ? 'retrait_' : 'resultat_').$geste, $correction);

            return $resultat;
        }, 3);
    }

    private function brouillon(User $acteur, TeachingAssignment $cours, Enrollment $inscription, ?AcademicResult $resultat, int $note): AcademicResult
    {
        abort_if($resultat?->published_at !== null, 409);
        if ($resultat) {
            $resultat->revision++;
        } else {
            $resultat = new AcademicResult;
            $resultat->academic_group_id = $cours->academic_group_id;
            $resultat->enrollment_id = $inscription->id;
            $resultat->subject = $cours->subject;
        }
        $resultat->score = (string) $note;
        $resultat->author_assignment_id = $cours->id;
        $resultat->save();
        $resultat->tracer($acteur, $cours, 'resultat_saisir');

        return $resultat;
    }

    /** Personne d'autre que les professeurs du cours n'a vu un brouillon : son auteur l'efface seul. */
    private function effacer(User $acteur, TeachingAssignment $cours, AcademicResult $resultat): AcademicResult
    {
        abort_if($resultat->published_at !== null, 409);
        abort_unless($resultat->auteur->user_id === $acteur->id, 403);
        $resultat->tracer($acteur, $cours, 'resultat_effacer');
        $resultat->delete();

        return $resultat;
    }

    /** Sans note proposée, c'est le retrait qui est demandé. */
    private function proposer(User $acteur, TeachingAssignment $cours, AcademicResult $resultat, ?int $note, string $motif): ResultCorrection
    {
        if ($note !== null && (int) $resultat->score === $note) {
            throw ValidationException::withMessages(['note' => 'La note proposée est déjà celle qui a été communiquée.']);
        }
        $precedente = $resultat->attente()->lockForUpdate()->first();
        if ($precedente) {
            abort_if($precedente->recevable(), 409);
            $precedente->status = 'caduque';
            $precedente->save();
            $resultat->tracer($acteur, $cours, 'correction_caduque', $precedente);
        }
        $correction = new ResultCorrection;
        $correction->forceFill(['academic_result_id' => $resultat->id, 'academic_group_id' => $cours->academic_group_id,
            'subject' => $cours->subject, 'result_revision' => $resultat->revision + 1, 'previous_score' => $resultat->score, 'proposed_score' => $note === null ? null : (string) $note,
            'kind' => $note === null ? 'retrait' : 'note',
            'reason' => $motif, 'author_assignment_id' => $cours->id, 'author_id' => $acteur->id])->save();

        return $correction;
    }

    private function decider(User $acteur, TeachingAssignment $cours, AcademicResult $resultat, string $id, bool $accepter): ResultCorrection
    {
        $proposition = $resultat->attente()->lockForUpdate()->findOrFail($id);
        abort_if($proposition->author_id === $acteur->id, 403);
        abort_unless($proposition->result_revision === $resultat->revision && $proposition->previous_score === $resultat->score, 409);
        if ($accepter) {
            $auteur = $proposition->auteur()->enCours()->whereJsonContains('permissions', 'corriger')->sharedLock()->first();
            abort_unless($auteur && $this->cadre->liste($auteur, $auteur->user)->whereKey($resultat->enrollment_id)->exists(), 409);
            $resultat->score = $proposition->proposed_score;
            $resultat->withdrawn_at = $proposition->retrait() ? now() : null;
        }
        $proposition->reviewer_assignment_id = $cours->id;
        $proposition->reviewer_id = $acteur->id;
        $proposition->reviewed_at = now();
        $proposition->status = $accepter ? 'acceptee' : 'refusee';
        $proposition->save();

        return $proposition;
    }
}
