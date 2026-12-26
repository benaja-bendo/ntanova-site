<?php

namespace App\Actions\Rubriques;

use App\Actions\Ecoles\PrevenirEcole;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\ConflitElement;
use App\Actions\Pages\RetourEnLigne;
use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Motif;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SuivreRubrique
{
    public function __construct(
        private ProposerRubrique $proposer,
        private ContenuRubrique $contenu,
        private ElementRubrique $element,
        private VerifierRepresentationSite $representation,
        private PrevenirEcole $prevenir,
        private RetourEnLigne $retour,
    ) {}

    /** @param array<string,mixed> $champs */
    public function agir(User $acteur, string $siteId, string $id, ?string $mandatId, array $champs): void
    {
        $base = Validator::make($champs, [
            'geste' => 'required|in:preciser,repondre,approuver,refuser,annuler,transmettre,confirmer',
            'revision' => 'required|integer|min:1',
        ])->validate();

        DB::transaction(function () use ($acteur, $siteId, $id, $mandatId, $champs, $base): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->proposer->site($agent, $siteId, $mandatId, true);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            $geste = $base['geste'];
            $this->autoriser($item, $site, $agent, $mandat, $geste);
            if ($item->dejaRepondu($agent, $geste, (int) $base['revision'])) {
                return;
            }
            if ($item->revision !== (int) $base['revision']) {
                ConflitElement::dejaTraitee($item->etat($mandat !== null));
            }

            // Refuser ou reprendre un retrait urgent, c'est remettre en ligne : cela attend aussi.
            if (in_array($geste, ['refuser', 'annuler'], true) && $item->urgent && DesaccordOuvert::sur($site) && $this->retour->quoi($item, $site) !== null) {
                DesaccordOuvert::exiger($site, $mandat ? DesaccordOuvert::PAS_ENCORE : DesaccordOuvert::RESTE_CACHE);
            }
            if ($geste === 'annuler') {
                abort_unless(in_array($item->status, CampusSectionProposal::EN_COURS, true), 409);
                if ($mandat === null && $item->urgent && $this->retour->quoi($item, $site) !== null) {
                    throw ValidationException::withMessages(['demande' => RetourEnLigne::A_DEUX]);
                }
                if ($mandat && $item->assistee()) {
                    $item->retirerAccordDeEcole($agent);
                } else {
                    $item->status = 'retiree';
                }
                $this->contenu->nettoyerFichiersTemporaires($item);
            } elseif ($geste === 'transmettre') {
                $this->transmettre($item, $site);
            } elseif ($mandat && $item->assistee()) {
                $this->repondrePourEcole($item, $site, $agent, $mandat, $geste, $champs);
            } else {
                $this->decider($item, $site, $agent, $mandat, $geste, $champs);
            }

            $item->revision++;
            $item->save();
            $item->tracer($agent, $geste, $mandat?->id);
            if ($geste === 'transmettre') {
                $this->prevenir->handle($item);
            }
        }, 3);
    }

    private function autoriser(CampusSectionProposal $item, Campus $site, User $acteur, ?SchoolMembership $mandat, string $geste): void
    {
        $auteur = $item->author_id === $acteur->id;
        if ($mandat) {
            abort_unless($item->visibleParEcole(), 404);
            abort_unless(match ($geste) {
                'confirmer', 'refuser' => $item->assistee() && ! $auteur
                    && (! $this->element->estCommun($item) || $this->proposer->peutCommun($acteur, $site, $mandat)),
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
            $geste === 'transmettre' => ! $item->membership_id && ! $item->urgent && ($auteur || $decide),
            in_array($geste, ['repondre', 'annuler'], true) => ! $item->membership_id && $auteur,
            $geste === 'preciser' => ! $item->participe($acteur),
            in_array($geste, ['approuver', 'refuser'], true) => ! $item->participe($acteur) && $decide,
            default => false,
        }, 403);
    }

    /** Une demande préparée avant que l'école ait son compte la rejoint. */
    private function transmettre(CampusSectionProposal $item, Campus $site): void
    {
        abort_unless(in_array($item->status, CampusSectionProposal::EN_COURS, true) && $this->representation->ecoleConfirme($site), 409);
        DesaccordOuvert::exiger($site);
        $this->element->conflit($item, $site)?->bloquer(ConflitElement::A_REPRENDRE);
        $item->decided_by = null;
        $item->decided_at = null;
        $item->envoyerAEcole();
    }

    /** L'école confirme avec son mandat, ou refuse en disant pourquoi. Une correction dépassée se refuse encore, elle ne se confirme plus.
     * @param  array<string,mixed>  $champs
     */
    private function repondrePourEcole(CampusSectionProposal $item, Campus $site, User $agent, SchoolMembership $mandat, string $geste, array $champs): void
    {
        if ($item->status !== 'a_confirmer') {
            ConflitElement::dejaTraitee($item->etat(true));
        }
        if ($geste === 'refuser') {
            $item->noterRefusDeEcole($agent, $champs);
            $this->contenu->nettoyerFichiersTemporaires($item);

            return;
        }
        $this->element->conflit($item, $site)?->bloquer(ConflitElement::NOUVELLE_VERSION);
        $item->noterAccordDeEcole($agent, $mandat);
    }

    /** @param array<string,mixed> $champs */
    private function decider(CampusSectionProposal $item, Campus $site, User $agent, ?SchoolMembership $mandat, string $geste, array $champs): void
    {
        // L'acceptation, la question et la réponse regardent l'élément en ligne. Une demande dépassée se refuse aussi une fois acceptée,
        // ou pendant qu'elle attend une réponse.
        $conflit = in_array($geste, ['approuver', 'repondre', 'preciser'], true) || ($geste === 'refuser' && in_array($item->status, ['precision', 'acceptee'], true)) ? $this->element->conflit($item, $site) : null;
        $etat = match (true) {
            $geste === 'preciser' && in_array($item->status, ['envoyee', 'acceptee'], true) => 'precision',
            $geste === 'repondre' && $item->status === 'precision' => 'envoyee',
            $geste === 'refuser' && ($item->status === 'envoyee' || $conflit !== null) => 'refusee',
            $geste === 'approuver' && $item->status === 'envoyee' => 'acceptee',
            default => abort(409),
        };
        if ($geste === 'preciser') {
            $conflit?->bloquer();
        }
        if ($geste === 'repondre') {
            $conflit?->bloquer($mandat ? ConflitElement::DEPASSEE : ConflitElement::A_REPRENDRE);
        }

        if ($geste !== 'approuver') {
            $texte = $geste === 'repondre' ? Validator::make($champs, ['message' => 'required|string|max:500'], [
                'message.required' => 'Il manque le motif ou la réponse à transmettre.',
                'message.max' => 'Ce texte est trop long : 500 caractères au plus.',
            ])->validate()['message'] : Motif::pour($geste, $champs);
            $item->dialogue = [...($item->dialogue ?? []), ['geste' => $geste, 'texte' => $texte, 'le' => ContenuRubrique::jour()]];
        }

        if ($geste === 'repondre' && $mandat) {
            Validator::make($champs, ['confirmation' => 'accepted'], [
                'confirmation.accepted' => 'Confirmez la proposition au nom de votre établissement.',
            ])->validate();
            $item->confirmed_by = $agent->id;
            $item->membership_id = $mandat->id;
            $item->membership_revision = $mandat->revision;
            $item->function_revision = $mandat->fonction?->revision;
        }

        if ($geste === 'approuver') {
            $conflit?->bloquer();
            if (! $item->cacheEnUrgence()) {
                DesaccordOuvert::exiger($site);
            }
            $this->representation->exigerCompteDuMot($item, $site);
            $this->origineActive($item);
        }

        if ($geste === 'refuser') {
            $this->contenu->nettoyerFichiersTemporaires($item);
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

    public function origineActive(CampusSectionProposal $item): void
    {
        $auteur = User::query()->whereNotNull('email_verified_at')->sharedLock()->find($item->confirmed_by ?? $item->author_id);
        abort_unless($auteur !== null || $item->assistee(), 409);
        if (! $item->membership_id) {
            abort_unless($auteur?->peutEnInterne('relire') === true, 409);
            if (! $item->urgent) {
                $this->representation->exigerSansCompte($item->campus);
            }

            return;
        }

        $actif = $item->mandatEncoreValable($auteur);
        $autorise = $actif !== null && ($this->element->estCommun($item)
            ? $this->proposer->peutCommun($auteur, $item->campus, $actif)
            : Campus::query()->visiblesPar($auteur, $actif, PermissionEcole::ProposerSite)->whereKey($item->campus_id)->exists());

        if (! $autorise) {
            throw ValidationException::withMessages([
                'mandat' => $item->assistee()
                    ? 'L’accès de la personne qui a confirmé a changé. Annule cette demande, puis prépare-la de nouveau : l’école la confirmera.'
                    : 'L’autorisation a changé. Demande à l’équipe en fonction de confirmer la proposition.',
            ]);
        }
    }
}
