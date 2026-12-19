<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProposerHoraires
{
    /** @param list<string> $horaires */
    public function handle(User $auteur, string $mandatId, string $siteId, string $envoi, int $version, array $horaires): PageProposal
    {
        $horaires = PageProposal::normaliser($horaires);
        try {
            return DB::transaction(function () use ($auteur, $mandatId, $siteId, $envoi, $version, $horaires): PageProposal {
                $site = Campus::query()->lockForUpdate()->findOrFail($siteId);
                $mandat = SchoolMembership::query()->disponibles($auteur)->sharedLock()->findOrFail($mandatId);
                abort_unless($auteur->can('propose', [$site, $mandat]), 404);

                $precedente = PageProposal::where('request_id', $envoi)->first();
                if ($precedente) {
                    abort_unless($precedente->membership_id === $mandatId && $precedente->author_id === $auteur->id
                        && $precedente->campus_id === $siteId && $precedente->shifts === $horaires
                        && $precedente->base_version === $version, 409);

                    return $precedente;
                }
                abort_if($site->page_version !== $version || PageProposal::ouvertes()->where('campus_id', $siteId)->exists(), 409);
                if ($site->shifts === $horaires) {
                    throw ValidationException::withMessages(['horaires' => 'Ces horaires figurent déjà sur la page.']);
                }
                $proposition = new PageProposal;
                $proposition->forceFill([
                    'request_id' => $envoi, 'membership_id' => $mandatId, 'author_id' => $auteur->id,
                    'campus_id' => $siteId, 'institution_id' => $site->institution_id, 'base_version' => $version,
                    'shifts' => $horaires, 'status' => 'envoyee', 'revision' => 1,
                ])->save();
                $proposition->tracer($auteur, 'envoyer');

                return $proposition;
            });
        } catch (UniqueConstraintViolationException) {
            abort(409);
        }
    }
}
