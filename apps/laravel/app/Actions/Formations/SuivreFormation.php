<?php

namespace App\Actions\Formations;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\ConflitElement;
use App\Models\Campus;
use App\Models\ProgramProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Motif;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SuivreFormation
{
    public function __construct(
        private ProposerFormation $proposer,
        private ElementFormation $element,
        private VerifierRepresentationSite $representation,
        private PrevenirEcole $prevenir,
    ) {}

    /** @param array<string,mixed> $champs */
    public function agir(User $acteur, string $siteId, string $id, ?string $mandatId, array $champs): void
    {
        $base = Validator::make($champs, [
            'geste' => 'required|in:contacter,recueillir,preciser,repondre,approuver,refuser,annuler,transmettre,confirmer',
            'revision' => 'required|integer|min:1',
        ])->validate();
        DB::transaction(function () use ($acteur, $siteId, $id, $mandatId, $champs, $base): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->proposer->site($agent, $siteId, $mandatId, true);
            $item = ProgramProposal::query()->where('campus_id', $siteId)->lockForUpdate()->findOrFail($id);
            $geste = $base['geste'];
            $this->autoriser($item, $agent, $mandat, $geste);
            if ($item->dejaRepondu($agent, $geste, (int) $base['revision'])) {
                return;
            }
            if ($item->revision !== (int) $base['revision']) {
                ConflitElement::dejaTraitee($item->etat($mandat !== null));
            }
            if ($geste === 'annuler') {
                abort_unless(in_array($item->status, [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS], true), 409);
                if ($mandat && $item->assistee()) {
                    $item->retirerAccordDeEcole($agent);
                } else {
                    $item->status = 'retiree';
                }
            } elseif (in_array($geste, ['contacter', 'recueillir'], true)) {
                $this->recueillir($item, $geste, $champs);
            } elseif ($geste === 'transmettre') {
                $this->transmettre($item, $site);
            } elseif ($mandat && $item->assistee()) {
                $this->repondrePourEcole($item, $agent, $mandat, $geste, $champs);
            } else {
                $this->decider($item, $agent, $mandat, $geste, $champs);
            }
            $item->revision++;
            $item->save();
            $item->tracer($agent, $geste, $mandat?->id);
            if ($geste === 'transmettre') {
                $this->prevenir->handle($item);
            }
        }, 3);
    }

    private function autoriser(ProgramProposal $item, User $acteur, ?SchoolMembership $mandat, string $geste): void
    {
        $auteur = $item->author_id === $acteur->id;
        if ($mandat) {
            abort_unless($item->visibleParEcole() && $item->proposed_at, 404);
            abort_unless(match ($geste) {
                'confirmer', 'refuser' => $item->assistee() && ! $auteur,
                'repondre' => $item->parEcole(),
                'annuler' => $item->participe($acteur),
                default => false,
            }, 403);

            return;
        }

        $decide = $acteur->peutEnInterne('decider');
        abort_unless(match (true) {
            // Une fois chez l'école, NTanova ne peut plus que reprendre sa demande.
            $item->assistee() => $geste === 'annuler' && ($auteur || $decide),
            $geste === 'transmettre' => ! $item->membership_id && ($auteur || $decide),
            in_array($geste, ['contacter', 'recueillir', 'repondre', 'annuler'], true) => ! $item->membership_id && $auteur,
            $geste === 'preciser' => ! $item->participe($acteur),
            in_array($geste, ['approuver', 'refuser'], true) => ! $item->participe($acteur) && $decide,
            default => false,
        }, 403);
    }

    /** Une demande préparée avant que l'école ait son compte la rejoint. */
    private function transmettre(ProgramProposal $item, Campus $site): void
    {
        abort_unless(in_array($item->status, ProgramProposal::EN_COURS, true) && $this->representation->ecoleConfirme($site), 409);
        $this->element->conflit($item)?->bloquer(ConflitElement::A_REPRENDRE);
        $item->decided_by = null;
        $item->decided_at = null;
        $item->envoyerAEcole();
    }

    /** L'école confirme avec son mandat, ou refuse en disant pourquoi. Une correction dépassée se refuse encore, elle ne se confirme plus.
     * @param  array<string,mixed>  $champs
     */
    private function repondrePourEcole(ProgramProposal $item, User $agent, SchoolMembership $mandat, string $geste, array $champs): void
    {
        if ($item->status !== 'a_confirmer') {
            ConflitElement::dejaTraitee($item->etat(true));
        }
        if ($geste === 'refuser') {
            $item->noterRefusDeEcole($agent, $champs);

            return;
        }
        $this->element->conflit($item)?->bloquer(ConflitElement::NOUVELLE_VERSION);
        $item->noterAccordDeEcole($agent, $mandat);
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
            ], ['effectue.accepted' => 'Confirme que tu as réellement contacté l’établissement.'], ['canal' => '« Comment as-tu joint l’établissement ? »', 'date' => '« Date du contact »'])->validate();
            $item->evidence = $preuve + ['contact' => $donnees['date'], 'canal' => $donnees['canal']];
            $item->status = 'contactee';

            return;
        }
        $donnees = Validator::make($champs, [
            'date' => [...$date, 'after_or_equal:'.$preuve['contact']],
            'reponse' => 'required|string|max:600', 'origine_confirmee' => 'accepted',
        ], [
            'date.after_or_equal' => 'La réponse ne peut pas précéder la prise de contact.',
            'origine_confirmee.accepted' => 'Vérifie que la réponse vient bien de l’établissement.',
        ], ['date' => '« Date de la réponse »', 'reponse' => '« Réponse reçue »'])->validate();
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
            $texte = $geste === 'repondre' ? Validator::make($champs, ['message' => 'required|string|max:500'], [
                'message.required' => 'Il manque le motif ou la réponse à transmettre.',
                'message.max' => 'Ce texte est trop long : 500 caractères au plus.',
            ])->validate()['message'] : Motif::pour($geste, $champs);
            $item->dialogue = [...($item->dialogue ?? []), ['geste' => $geste, 'texte' => $texte, 'le' => ContenuFormation::jour()]];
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
        abort_unless($auteur !== null || $item->assistee(), 409);
        if (! $item->membership_id) {
            abort_unless($auteur?->peutEnInterne('relire') === true && isset($item->evidence['recu']), 409);
            $this->representation->exigerSansCompte($item->campus);

            return;
        }
        $actif = $auteur ? SchoolMembership::query()->disponibles($auteur)->sharedLock()->find($item->membership_id) : null;
        if ($actif?->school_function_id) {
            $actif->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($actif->school_function_id));
        }
        if (! $actif || $actif->revision !== $item->membership_revision || $actif->fonction?->revision !== $item->function_revision
            || ! $auteur->can('propose', [Campus::findOrFail($item->campus_id), $actif])) {
            throw ValidationException::withMessages([
                'mandat' => $item->assistee()
                    ? 'L’accès de la personne qui a confirmé a changé. Annule cette demande, puis prépare-la de nouveau : l’école la confirmera.'
                    : 'L’autorisation a changé. Demande à l’équipe en fonction de confirmer la proposition.',
            ]);
        }
    }
}
