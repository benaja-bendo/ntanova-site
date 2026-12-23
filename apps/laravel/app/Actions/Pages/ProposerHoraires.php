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
    public function __construct(private ElementHoraires $element) {}

    /**
     * @param  int  $version  La version de la page que l'école avait sous les yeux.
     * @param  list<string>  $horaires
     */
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
                    if (in_array($precedente->status, ['refusee', 'retiree', 'remplacee'], true)) {
                        ConflitElement::dejaTraitee(PageProposal::ETATS[$precedente->status]);
                    }

                    return $precedente;
                }
                abort_if($version > $site->page_version, 409);
                if (PageProposal::ranger($site->shifts) === $horaires) {
                    throw ValidationException::withMessages(['horaires' => 'Ces horaires figurent déjà sur la page.']);
                }
                $enCours = PageProposal::query()->where('campus_id', $siteId)->whereIn('status', PageProposal::EN_COURS)->lockForUpdate()->first();
                if ($enCours) {
                    // Seule une demande dépassée laisse sa place : les autres attendent leur décision ou leur retrait.
                    if (! $this->element->conflit($enCours, $site)) {
                        throw ValidationException::withMessages(['horaires' => 'Des horaires attendent déjà une décision. Retirez cette demande pour en envoyer une autre.']);
                    }
                    $enCours->status = 'remplacee';
                    $enCours->revision++;
                    $enCours->save();
                    $enCours->tracer($auteur, 'remplacer');
                }
                $proposition = new PageProposal;
                $proposition->forceFill([
                    'request_id' => $envoi, 'membership_id' => $mandatId, 'author_id' => $auteur->id,
                    'campus_id' => $siteId, 'institution_id' => $site->institution_id, 'base_version' => $version,
                    'shifts' => $horaires, 'shifts_before' => PageProposal::ranger($site->shifts), 'status' => 'envoyee', 'revision' => 1,
                ])->save();
                $proposition->tracer($auteur, 'envoyer');

                return $proposition;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409);
        }
    }
}
