<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\ConflitElement;
use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SuivreRubrique
{
    public function __construct(private ProposerRubrique $proposer, private ContenuRubrique $contenu, private ElementRubrique $element) {}

    /** @param array<string,mixed> $champs */
    public function agir(User $acteur, string $siteId, string $id, ?string $mandatId, array $champs): void
    {
        $base = Validator::make($champs, [
            'geste' => 'required|in:preciser,repondre,approuver,refuser,annuler',
            'revision' => 'required|integer|min:1',
        ])->validate();

        DB::transaction(function () use ($acteur, $siteId, $id, $mandatId, $champs, $base): void {
            $agent = User::query()->whereNotNull('email_verified_at')->sharedLock()->findOrFail($acteur->id);
            [$site, $mandat] = $this->proposer->site($agent, $siteId, $mandatId, true);
            $item = CampusSectionProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            $geste = $base['geste'];
            $this->autoriser($item, $agent, $mandat, $geste);
            if ($item->revision !== (int) $base['revision']) {
                ConflitElement::dejaTraitee(CampusSectionProposal::ETATS[$item->status]);
            }

            if ($geste === 'annuler') {
                abort_unless(in_array($item->status, CampusSectionProposal::EN_COURS, true), 409);
                $item->status = 'retiree';
                $this->contenu->nettoyerFichiersTemporaires($item);
            } else {
                $this->decider($item, $site, $agent, $mandat, $geste, $champs);
            }

            $item->revision++;
            $item->save();
            $item->tracer($agent, $geste);
        }, 3);
    }

    private function autoriser(CampusSectionProposal $item, User $acteur, ?SchoolMembership $mandat, string $geste): void
    {
        if ($mandat) {
            abort_unless($item->membership_id !== null, 404);
            abort_unless($geste === 'repondre' || ($geste === 'annuler' && $item->participe($acteur)), 403);

            return;
        }

        abort_unless(match ($geste) {
            'repondre', 'annuler' => ! $item->membership_id && $item->author_id === $acteur->id,
            'preciser' => ! $item->participe($acteur),
            'approuver', 'refuser' => ! $item->participe($acteur) && $acteur->peutEnInterne('decider'),
            default => false,
        }, 403);
    }

    /** @param array<string,mixed> $champs */
    private function decider(CampusSectionProposal $item, Campus $site, User $agent, ?SchoolMembership $mandat, string $geste, array $champs): void
    {
        // L'acceptation et la réponse regardent l'élément en ligne. Une demande dépassée se refuse aussi une fois acceptée,
        // ou pendant qu'elle attend une réponse.
        $conflit = in_array($geste, ['approuver', 'repondre'], true) || ($geste === 'refuser' && in_array($item->status, ['precision', 'acceptee'], true)) ? $this->element->conflit($item, $site) : null;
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
        abort_unless($auteur !== null, 409);
        if (! $item->membership_id) {
            abort_unless($auteur->peutEnInterne('relire'), 409);

            return;
        }

        $actif = SchoolMembership::query()->disponibles($auteur)->sharedLock()->find($item->membership_id);
        if ($actif?->school_function_id) {
            $actif->setRelation('fonction', SchoolFunction::query()->sharedLock()->findOrFail($actif->school_function_id));
        }

        $toucheCommun = ($item->section === 'photos' && ($item->payload['apres']['kind'] ?? $item->payload['kind'] ?? null) === 'logo')
            || ($item->section === 'identite' && (bool) ($item->payload['touche_commun'] ?? false))
            || $item->section === 'mot_direction';
        $permission = $toucheCommun ? PermissionEcole::ProposerCommun : PermissionEcole::ProposerSite;

        $autorise = $actif !== null
            && Campus::query()->visiblesPar($auteur, $actif, $permission)->whereKey($item->campus_id)->exists();
        if ($autorise && $toucheCommun && $actif->campus_id !== null) {
            $autorise = ! Campus::query()->active()
                ->where('institution_id', $item->institution_id)
                ->whereKeyNot($item->campus_id)
                ->exists();
        }

        if (! $actif || $actif->revision !== $item->membership_revision || $actif->fonction?->revision !== $item->function_revision || ! $autorise) {
            throw ValidationException::withMessages([
                'mandat' => 'L’autorisation a changé. Demandez à l’équipe en fonction de confirmer la proposition.',
            ]);
        }
    }
}
