<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Illuminate\Support\Carbon;

/** Les refus encore d'actualité, avec la raison que cette personne peut lire : « Ma page » et l'accueil de l'école les montrent. */
final class RefusRecus
{
    /**
     * Le dernier refus de chaque carte, tant qu'aucune demande n'a été envoyée ou publiée depuis.
     *
     * @return array<string, array{le:Carbon, motif:string, url:?string, item:CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement}>
     */
    public function pour(Campus $site, ?SchoolMembership $mandat): array
    {
        $refus = $depuis = [];
        $noter = function (string $cle, ?Carbon $refuse, string $motif, array $suites, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, ?string $url = null) use (&$refus, &$depuis): void {
            $depuis[$cle] = max($depuis[$cle] ?? null, ...$suites);
            if ($refuse && (! isset($refus[$cle]) || $refuse->gt($refus[$cle]['le']))) {
                $refus[$cle] = ['le' => $refuse, 'motif' => $motif, 'url' => $url, 'item' => $item];
            }
        };
        $raison = fn (?array $dialogue): string => (string) (collect($dialogue)->where('geste', 'refuser')->last()['texte'] ?? '');

        // L'école ne lit que le refus de ses propres demandes, mais ce que NTanova a publié depuis le remplace aussi.
        foreach (CampusSectionProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter($item->section, $lisible && $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue),
                [$lisible ? $item->created_at : null, $item->published_at], $item);
        }
        foreach (ProgramProposal::query()->where('campus_id', $site->id)->whereNotNull('proposed_at')->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter('formations', $lisible && $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue),
                [$lisible ? $item->proposed_at : null, $item->published_at], $item);
        }
        foreach (PageProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $noter('enseignement', $item->status === 'refusee' ? $item->decided_at : null, $raison($item->dialogue), [$item->created_at], $item,
                $mandat ? route('horaires.fiche', [$mandat, $site]) : route('admin.publication.index'));
        }
        foreach (PublicationAgreement::query()->where('campus_id', $site->id)->get() as $item) {
            $noter($item->section->value, $item->status === 'refuse' ? $item->closed_at : null, (string) ($mandat ? $item->raisonPourEcole() : $item->answer), [$item->created_at, $item->published_at], $item);
        }

        return array_filter($refus, fn (array $dernier, string $cle): bool => ! $depuis[$cle]?->gt($dernier['le']), ARRAY_FILTER_USE_BOTH);
    }
}
