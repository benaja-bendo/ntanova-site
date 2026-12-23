<?php

namespace App\Actions\Formations;

use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\ProgramProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SuivreFormation
{
    public function __construct(private ProposerFormation $proposer, private ElementFormation $element) {}

    /** @param array<string,mixed> $champs */
    public function agir(User $acteur, string $siteId, string $id, ?string $mandatId, array $champs): void
    {
        $base = Validator::make($champs, [
            'geste' => 'required|in:contacter,recueillir,preciser,repondre,approuver,refuser,annuler',
            'revision' => 'required|integer|min:1',
        ])->validate();
        DB::transaction(function () use ($acteur, $siteId, $id, $mandatId, $champs, $base): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [, $mandat] = $this->proposer->site($agent, $siteId, $mandatId, true);
            $item = ProgramProposal::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            $geste = $base['geste'];
            $this->autoriser($item, $agent, $mandat, $geste);
            if ($item->revision !== (int) $base['revision']) {
                ConflitElement::dejaTraitee(ProgramProposal::ETATS[$item->status]);
            }
            if ($geste === 'annuler') {
                abort_unless(in_array($item->status, [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS], true), 409);
                $item->status = 'retiree';
            } else {
                if (in_array($geste, ['contacter', 'recueillir'], true)) {
                    $this->recueillir($item, $geste, $champs);
                } else {
                    $this->decider($item, $agent, $mandat, $geste, $champs);
                }
            }
            $item->revision++;
            $item->save();
            $item->tracer($agent, $geste);
        }, 3);
    }

    private function autoriser(ProgramProposal $item, User $acteur, ?SchoolMembership $mandat, string $geste): void
    {
        if ($mandat) {
            abort_unless($item->membership_id && $item->proposed_at, 404);
            abort_unless($geste === 'repondre' || ($geste === 'annuler' && $item->participe($acteur)), 403);

            return;
        }

        abort_unless(match ($geste) {
            'contacter','recueillir','repondre','annuler' => ! $item->membership_id && $item->author_id === $acteur->id,
            'preciser' => ! $item->participe($acteur),
            'approuver','refuser' => ! $item->participe($acteur) && $acteur->peutEnInterne('decider'),
            default => false,
        }, 403);
    }

    /** @param array<string,mixed> $champs */
    private function recueillir(ProgramProposal $item, string $geste, array $champs): void
    {
        abort_unless($item->status === ($geste === 'contacter' ? 'preparee' : 'contactee'), 409);
        $jour = ContenuFormation::jour();
        $date = ['required', 'date_format:Y-m-d', 'before_or_equal:'.$jour];
        $preuve = $item->evidence;
        if ($geste === 'contacter') {
            $donnees = Validator::make($champs, [
                'canal' => 'required|in:appel,message,rencontre', 'date' => $date, 'effectue' => 'accepted',
            ], ['effectue.accepted' => 'Confirmez que vous avez réellement contacté l’établissement.'])->validate();
            $item->evidence = $preuve + ['contact' => $donnees['date'], 'canal' => $donnees['canal']];
            $item->status = 'contactee';

            return;
        }
        $donnees = Validator::make($champs, [
            'date' => [...$date, 'after_or_equal:'.$preuve['contact']],
            'reponse' => 'required|string|max:600', 'origine_confirmee' => 'accepted',
        ], [
            'date.after_or_equal' => 'La réponse ne peut pas précéder la prise de contact.',
            'origine_confirmee.accepted' => 'Vérifiez que la réponse vient bien de l’établissement.',
        ])->validate();
        $item->evidence = $preuve + ['recu' => $donnees['date'], 'reponse' => $donnees['reponse']];
        $item->status = 'recue';
    }

    /** @param array<string,mixed> $champs */
    private function decider(ProgramProposal $item, User $agent, ?SchoolMembership $mandat, string $geste, array $champs): void
    {
        // L'acceptation et la réponse regardent l'élément en ligne. Une demande dépassée se refuse aussi une fois acceptée,
        // ou pendant qu'elle attend une réponse.
        $conflit = in_array($geste, ['approuver', 'repondre'], true) || ($geste === 'refuser' && in_array($item->status, ['precision', 'acceptee'], true)) ? $this->element->conflit($item) : null;
        $etat = match (true) {
            $geste === 'preciser' && in_array($item->status, ['envoyee', 'acceptee'], true) => 'precision',
            $geste === 'repondre' && $item->status === 'precision' => 'envoyee',
            $geste === 'refuser' && ($item->status === 'envoyee' || $conflit !== null) => 'refusee',
            $geste === 'approuver' && $item->status === 'envoyee' => 'acceptee',
            default => abort(409),
        };
        if ($geste === 'repondre') {
            $conflit?->bloquer($mandat ? ConflitElement::DEPASSEE : ConflitElement::A_REPRENDRE);
        }
        if ($geste !== 'approuver') {
            $donnees = Validator::make($champs, ['message' => 'required|string|max:500'], [
                'message.required' => 'Précisez le motif ou la réponse à transmettre.',
            ])->validate();
            $item->dialogue = [...($item->dialogue ?? []), ['geste' => $geste, 'texte' => $donnees['message']]];
        }
        if ($geste === 'repondre' && $mandat) {
            Validator::make($champs, ['confirmation' => 'accepted'], ['confirmation.accepted' => 'Confirmez la proposition au nom de votre établissement.'])->validate();
            $item->confirmed_by = $agent->id;
            $item->membership_id = $mandat->id;
            $item->membership_revision = $mandat->revision;
            $item->function_revision = $mandat->fonction?->revision;
        }
        if ($geste === 'approuver') {
            $conflit?->bloquer();
            $this->origineActive($item);
        }
        if (in_array($geste, ['approuver', 'refuser'], true)) {
            $item->decided_by = $agent->id;
            $item->decided_at = now();
        } elseif ($geste === 'preciser') {
            $item->decided_by = null;
            $item->decided_at = null;
        }
        $item->status = $etat;
    }

    /** Après une passation, la direction en fonction peut reprendre la proposition en confirmant une précision. */
    public function origineActive(ProgramProposal $item): void
    {
        $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->find($item->confirmed_by ?? $item->author_id);
        abort_unless($auteur !== null, 409);
        if (! $item->membership_id) {
            abort_unless($auteur->peutEnInterne('relire') && isset($item->evidence['recu']), 409);

            return;
        }
        $actif = SchoolMembership::query()->disponibles($auteur)->sharedLock()->find($item->membership_id);
        if ($actif?->school_function_id) {
            $actif->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($actif->school_function_id));
        }
        if (! $actif || $actif->revision !== $item->membership_revision || $actif->fonction?->revision !== $item->function_revision
            || ! $auteur->can('propose', [Campus::findOrFail($item->campus_id), $actif])) {
            throw ValidationException::withMessages([
                'mandat' => 'L’autorisation a changé. Demandez à l’équipe en fonction de confirmer la proposition.',
            ]);
        }
    }
}
