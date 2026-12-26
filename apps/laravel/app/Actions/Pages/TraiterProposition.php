<?php

namespace App\Actions\Pages;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\Demandes\Motif;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TraiterProposition
{
    public function __construct(private ElementHoraires $element) {}

    public function handle(User $acteur, string $id, string $geste, int $revision, ?string $message = null, ?string $mandatId = null, ?string $siteId = null): void
    {
        DB::transaction(function () use ($acteur, $id, $geste, $revision, $message, $mandatId, $siteId): void {
            $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
            $site = Campus::query()->active()->lockForUpdate()->findOrFail($siteId ?? PageProposal::findOrFail($id)->campus_id);
            $proposition = PageProposal::query()->where('campus_id', $site->id)->lockForUpdate()->findOrFail($id);
            if ($mandatId !== null) {
                $mandat = SchoolMembership::query()->disponibles($acteur)->sharedLock()->findOrFail($mandatId);
                abort_unless($acteur->can('propose', [$site, $mandat]), 404);
                abort_unless($geste === 'repondre' || ($geste === 'retirer' && $acteur->id === $proposition->author_id), 403);
            } else {
                abort_if($acteur->id === $proposition->author_id, 403);
                abort_unless(match ($geste) {
                    'preciser' => $acteur->peutEnInterne('relire'),
                    'approuver', 'refuser' => $acteur->peutEnInterne('decider'),
                    default => false,
                }, 403);
            }

            $etat = $proposition->status;
            if ($proposition->revision !== $revision) {
                ConflitElement::dejaTraitee($proposition->etat($mandatId !== null));
            }
            // Une demande en cours occupe la seule place du site : l'école peut toujours la retirer et NTanova la refuser.
            $enCours = in_array($etat, PageProposal::EN_COURS, true);
            $suivant = match (true) {
                $geste === 'retirer' && $enCours => 'retiree',
                $geste === 'preciser' && in_array($etat, ['envoyee', 'acceptee'], true) => 'precision',
                $geste === 'repondre' && $etat === 'precision' => 'envoyee',
                $geste === 'approuver' && $etat === 'envoyee' => 'acceptee',
                $geste === 'refuser' && $enCours => 'refusee',
                default => abort(409),
            };
            if (in_array($geste, ['approuver', 'preciser', 'repondre'], true)) {
                $conflit = $this->element->conflit($proposition, $site);
                $geste === 'repondre' ? $conflit?->bloquer(ConflitElement::DEPASSEE) : $conflit?->bloquer();
            }

            if ($geste === 'approuver') {
                DesaccordOuvert::exiger($site);
            }
            if (in_array($geste, ['preciser', 'repondre', 'refuser'], true)) {
                if ($geste !== 'repondre') {
                    $message = Motif::pour($geste, ['message' => $message]);
                } elseif (blank($message) || mb_strlen((string) $message) > 500) {
                    throw ValidationException::withMessages(['message' => 'Il manque un motif, en 500 caractères au plus.']);
                }
                $proposition->dialogue = [...$proposition->dialogue, ['geste' => $geste, 'texte' => trim((string) $message)]];
            }
            if (in_array($geste, ['refuser', 'approuver'], true)) {
                $proposition->decided_by = $acteur->id;
                $proposition->decided_at = now();
            } elseif ($geste === 'preciser') {
                $proposition->decided_by = null;
                $proposition->decided_at = null;
            }
            $proposition->status = $suivant;
            $proposition->revision++;
            $proposition->save();
            $proposition->tracer($acteur, $geste);
        }, 3);
    }
}
