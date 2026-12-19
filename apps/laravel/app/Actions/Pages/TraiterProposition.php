<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TraiterProposition
{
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
            abort_if($proposition->revision !== $revision || $proposition->base_version !== $site->page_version, 409);
            $suivant = match (true) {
                $geste === 'retirer' && in_array($etat, ['envoyee', 'precision'], true) => 'retiree',
                $geste === 'preciser' && $etat === 'envoyee' => 'precision',
                $geste === 'repondre' && $etat === 'precision' => 'envoyee',
                $geste === 'approuver' && $etat === 'envoyee' => 'acceptee',
                $geste === 'refuser' && $etat === 'envoyee' => 'refusee',
                default => abort(409),
            };

            if (in_array($geste, ['preciser', 'repondre', 'refuser'], true)) {
                if (blank($message) || mb_strlen((string) $message) > 500) {
                    throw ValidationException::withMessages(['message' => 'Précisez le motif en 500 caractères au maximum.']);
                }
                $proposition->dialogue = [...$proposition->dialogue, ['geste' => $geste, 'texte' => trim((string) $message)]];
            }
            if (in_array($geste, ['refuser', 'approuver'], true)) {
                $proposition->decided_by = $acteur->id;
                $proposition->decided_at = now();
            }
            $proposition->status = $suivant;
            $proposition->revision++;
            $proposition->save();
            $proposition->tracer($acteur, $geste);
        });
    }
}
