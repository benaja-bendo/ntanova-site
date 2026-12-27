<?php

namespace App\Actions\Pages;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Les refus encore d'actualité, avec la raison que cette personne peut lire : « Ma page » et l'accueil de l'école les montrent. */
final class RefusRecus
{
    public function __construct(private RetourEnLigne $retour) {}

    /**
     * Les refus auxquels l'école n'a pas encore répondu, du plus récent au plus ancien. Une réponse n'efface que le refus
     * du même élément : renvoyer « Eau » laisse lire celui de « Clôture ».
     *
     * @return list<array{rubrique:string, le:Carbon, motif:string, url:?string, item:CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement}>
     */
    public function pour(Campus $site, ?SchoolMembership $mandat): array
    {
        $refus = $depuis = [];
        $noter = function (string $rubrique, array $elements, ?Carbon $refuse, string $motif, array $suites, CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, ?string $url = null) use (&$refus, &$depuis): void {
            foreach ($elements ?: [''] as $element) {
                $cle = $rubrique.':'.$element;
                $depuis[$cle] = max($depuis[$cle] ?? null, ...$suites);
                if ($refuse && (! isset($refus[$cle]) || $refuse->gt($refus[$cle]['le']))) {
                    $refus[$cle] = ['rubrique' => $rubrique, 'le' => $refuse, 'motif' => $motif, 'url' => $url, 'item' => $item];
                }
            }
        };
        // L'école ne lit que le refus de ses propres demandes, mais ce que NTanova a publié depuis le remplace aussi.
        foreach (CampusSectionProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter($item->section, $this->elements($item), $lisible && $item->status === 'refusee' ? $item->decided_at : null, (string) self::motif($item, $mandat !== null),
                [$lisible ? $item->created_at : null, $item->published_at], $item, $mandat && $lisible && $item->status === 'refusee' ? AdressesEcole::reprendre($site, $item, $mandat) : null);
        }
        foreach (ProgramProposal::query()->where('campus_id', $site->id)->whereNotNull('proposed_at')->with('formation')->get() as $item) {
            $lisible = $mandat === null || $item->parEcole();
            $noter('formations', [$item->program_id.'/'.$item->session_code], $lisible && $item->status === 'refusee' ? $item->decided_at : null, (string) self::motif($item, $mandat !== null),
                [$lisible ? $item->proposed_at : null, $item->published_at], $item, $mandat && $lisible && $item->status === 'refusee' ? AdressesEcole::reprendre($site, $item, $mandat) : null);
        }
        foreach (PageProposal::query()->where('campus_id', $site->id)->get() as $item) {
            $noter('enseignement', ['horaires'], $item->status === 'refusee' ? $item->decided_at : null, (string) self::motif($item, $mandat !== null), [$item->created_at], $item,
                $mandat ? route('horaires.fiche', [$mandat, $site]) : route('admin.publication.index'));
        }
        foreach (PublicationAgreement::query()->where('campus_id', $site->id)->get() as $item) {
            $noter($item->section->value, [], $item->status === 'refuse' ? $item->closed_at : null, (string) self::motif($item, $mandat !== null), [$item->created_at, $item->published_at], $item,
                $mandat && $item->status === 'refuse' ? AdressesEcole::reprendre($site, $item, $mandat) : null);
        }

        // Une même demande peut viser plusieurs éléments : elle se lit une fois, tant que l'un d'eux attend une réponse.
        return array_values(collect($refus)->reject(fn (array $dernier, string $cle): bool => (bool) $depuis[$cle]?->gt($dernier['le']))
            ->unique(fn (array $dernier): string => $dernier['item']->getMorphClass().$dernier['item']->getKey())->sortByDesc('le')->all());
    }

    /** La raison d'un refus, telle que ce lecteur peut la lire : l'école ne lit que la réponse à ses propres demandes. */
    public static function motif(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, bool $ecole): ?string
    {
        return match (true) {
            ! in_array($item->status, ['refusee', 'refuse'], true) => null,
            $item instanceof PublicationAgreement => $ecole ? $item->raisonPourEcole() : $item->answer,
            $ecole && ! $item instanceof PageProposal && ! $item->parEcole() => null,
            default => collect($item->dialogue)->where('geste', 'refuser')->last()['texte'] ?? null,
        };
    }

    /** Un retrait urgent refusé a rendu quelque chose aux familles : l'école le lit avec la réponse. */
    public function revient(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, Campus $site): ?string
    {
        $quoi = $item instanceof CampusSectionProposal ? $this->retour->quoi($item, $site) : null;

        return $quoi === null ? null : Str::ucfirst($quoi).RetourEnLigne::PHRASE.'.';
    }

    /** @return list<string> Ce que cette demande touche dans sa rubrique ; rien quand la rubrique n'a qu'une valeur. */
    private function elements(CampusSectionProposal $item): array
    {
        $contenu = $item->payload['apres'] ?? $item->payload['avant'] ?? [];

        return match ($item->section) {
            // La demande entière porte le nom de la rubrique : seuls ses éléments disent à quoi l'école a répondu.
            'equipements' => $item->operation === 'retirer' ? [(string) $item->target_key] : ContenuRubrique::equipementsVises($item->payload),
            'photos' => [$item->target_key ?? (string) ($contenu['kind'] ?? $item->payload['kind'] ?? '')],
            'admissions' => [$item->target_key ?? (string) ($contenu['school_year'] ?? '')],
            'agrements' => [$item->target_key ?? (string) ($contenu['reference'] ?? '')],
            'actualites' => [$item->target_key ?? (string) ($contenu['title'] ?? '')],
            default => [],
        };
    }
}
