<?php

namespace App\Actions\Trafic;

use App\Enums\MesureTrafic;
use App\Enums\Publication;
use App\Models\Campus;
use App\Support\Enseignement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Le trafic d'une période, en pages vues : jamais des personnes. Les chiffres s'arrêtent hier soir, pour ne comparer que des jours entiers.
 *
 * @phpstan-type Point array{jour: CarbonImmutable, vues: int, x: float, y: float}
 */
final class LireTrafic
{
    public const PERIODES = [7, 30, 90];

    /** En dessous, dans l'une des deux périodes, un pourcentage ne dit rien. */
    private const ASSEZ_POUR_COMPARER = 50;

    /** Une courbe demande plusieurs jours : deux points feraient une pente qui n'existe pas. */
    private const JOURS_POUR_UNE_COURBE = 5;

    private const LISTE = 10;

    /** @return array<string, mixed> */
    public function handle(int $periode): array
    {
        $aujourdhui = CarbonImmutable::now('Africa/Brazzaville')->startOfDay();
        $debut = $aujourdhui->subDays($periode);
        $fin = $aujourdhui->subDay();
        $premier = DB::table('public_traffic_daily')->min('day');
        $commence = $premier === null ? null : CarbonImmutable::parse($premier, 'Africa/Brazzaville')->startOfDay();

        $parJour = $this->vues()->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])->groupBy('day')->selectRaw('day, sum(hits)::bigint as vues')->pluck('vues', 'day');
        $total = (int) $parJour->sum();
        $avant = (int) $this->vues()->whereBetween('day', [$debut->subDays($periode)->toDateString(), $debut->subDay()->toDateString()])->sum('hits');
        $jours = collect(range(0, $periode - 1))->map(fn (int $rang): CarbonImmutable => $debut->addDays($rang))
            ->reject(fn (CarbonImmutable $jour): bool => $commence === null || $jour->lt($commence))
            ->map(fn (CarbonImmutable $jour): array => ['jour' => $jour, 'vues' => (int) ($parJour[$jour->toDateString()] ?? 0)])->values();

        return [
            'periode' => $periode, 'debut' => $debut, 'fin' => $fin, 'total' => $total,
            'phrase' => $this->phrase($periode, $total, $avant, $commence, $debut),
            'aujourdhui' => (int) $this->vues()->where('day', $aujourdhui->toDateString())->sum('hits'),
            'courbe' => $parJour->count() >= self::JOURS_POUR_UNE_COURBE ? $this->courbe($jours) : null,
            'jours' => $jours->where('vues', '>', 0)->reverse()->values(),
            'nombres' => $this->nombres($debut, $fin),
            'passages' => app(ParcoursPublic::class)->lire($debut, $fin),
            'clics' => app(ClicsFiche::class)->details($debut, $fin),
            'pages' => $this->pages($debut, $fin),
            'recherches' => $this->recherches($debut, $fin, true),
            'sansResultat' => $this->recherches($debut, $fin, false),
        ];
    }

    private function vues(): Builder
    {
        return DB::table('public_traffic_daily')->whereIn('event_type', array_map(fn (MesureTrafic $cas): string => $cas->value, array_filter(MesureTrafic::cases(), fn (MesureTrafic $cas): bool => $cas->estVisite())));
    }

    /** @return array{titre: string, detail: string} */
    private function phrase(int $periode, int $total, int $avant, ?CarbonImmutable $commence, CarbonImmutable $debut): array
    {
        $vues = self::enVues($total);
        if ($total === 0) {
            return ['titre' => 'Aucune page vue sur ces '.$periode.' jours.', 'detail' => $commence === null ? 'Le comptage n’a encore rien noté.' : ''];
        }
        if ($commence === null || $commence->gt($debut->subDays($periode))) {
            return ['titre' => $vues.'.', 'detail' => $commence === null ? '' : 'Le comptage a commencé le '.Enseignement::date($commence).' : il manque encore les '.$periode.' jours d’avant pour dire si ça monte.'];
        }
        if (min($total, $avant) < self::ASSEZ_POUR_COMPARER) {
            return ['titre' => $vues.'.', 'detail' => 'Les '.$periode.' jours d’avant : '.($avant === 0 ? 'aucune' : self::enVues($avant)).'. C’est trop peu pour dire si ça monte.'];
        }
        $ecart = (int) round(($total - $avant) * 100 / $avant);
        $compare = ', contre '.self::enNombre($avant).' les '.$periode.' jours d’avant';

        return ['titre' => match (true) {
            abs($ecart) < 5 => 'Ça ne bouge presque pas : '.$vues,
            $ecart > 0 => 'Ça monte : '.$vues,
            default => 'Ça baisse : '.$vues,
        }.$compare.'.', 'detail' => match (true) {
            abs($ecart) < 5 => '',
            // Au-delà du triple, « + 540 % » se lit moins bien que les deux nombres.
            $ecart > 200 => 'C’est plus du triple.',
            $ecart > 0 => $ecart."\u{A0}% de plus.",
            default => abs($ecart)."\u{A0}% de moins.",
        }];
    }

    /**
     * La courbe, en pourcentages du cadre : elle s'étire sans rétrécir ses mots.
     *
     * @param  Collection<int, array{jour: CarbonImmutable, vues: int}>  $jours
     * @return array{points: Collection<int, Point>, trait: string, haut: int, sommet: Point, dernier: Point}
     */
    private function courbe(Collection $jours): array
    {
        $haut = self::arrondi((int) $jours->max('vues'));
        $dernier = max(1, $jours->count() - 1);
        $points = $jours->map(fn (array $jour, int $rang): array => $jour + ['x' => round($rang * 100 / $dernier, 2), 'y' => round(100 - $jour['vues'] * 100 / $haut, 2)]);

        return [
            'points' => $points, 'haut' => $haut, 'trait' => $points->map(fn (array $point): string => $point['x'].','.$point['y'])->implode(' '),
            'sommet' => $points->sortByDesc('vues')->firstOrFail(), 'dernier' => $points->last() ?? $points->firstOrFail(),
        ];
    }

    /** Le haut de l'échelle : un nombre rond et pair, pour que son milieu soit rond aussi. */
    private static function arrondi(int $maximum): int
    {
        $unite = 10 ** max(0, strlen((string) max(1, $maximum)) - 1);
        foreach ([1, 2, 4, 6, 8, 10] as $fois) {
            if ($fois * $unite >= $maximum && $fois * $unite % 2 === 0) {
                return $fois * $unite;
            }
        }

        return 20 * $unite;
    }

    /** @return array<string, string> */
    private function nombres(CarbonImmutable $debut, CarbonImmutable $fin): array
    {
        $total = DB::table('public_traffic_daily')->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])->groupBy('event_type')->selectRaw('event_type, sum(hits)::bigint as total')->pluck('total', 'event_type');
        $dit = fn (MesureTrafic $cas, string $un, string $plusieurs): string => self::enNombre((int) ($total[$cas->value] ?? 0)).' '.((int) ($total[$cas->value] ?? 0) < 2 ? $un : $plusieurs);

        return [
            'Pages d’école' => $dit(MesureTrafic::VisiteFiche, 'page vue', 'pages vues'),
            'Recherches' => $dit(MesureTrafic::Recherche, 'recherche', 'recherches'),
            'Carte' => $dit(MesureTrafic::VisiteCarte, 'ouverture', 'ouvertures'),
            'Appeler, écrire ou trouver le chemin d’une école' => $dit(MesureTrafic::ClicContact, 'appui', 'appuis'),
            'Partager une page' => $dit(MesureTrafic::PartageFiche, 'appui', 'appuis'),
        ];
    }

    /** @return Collection<int, array{nom: string, lieu: ?string, adresse: ?string, vues: int}> Les écoles et les autres pages, dans une seule liste. */
    private function pages(CarbonImmutable $debut, CarbonImmutable $fin): Collection
    {
        $lignes = $this->vues()->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])->groupBy('event_type', 'campus_id')
            ->selectRaw('event_type, campus_id, sum(hits)::bigint as vues')->orderByDesc('vues')->orderBy('event_type')->orderBy('campus_id')->limit(self::LISTE)->get();
        $sites = Campus::withTrashed()->with('institution')->findMany($lignes->pluck('campus_id')->filter())->keyBy('id');

        return $lignes->map(function (object $ligne) use ($sites): array {
            $site = $ligne->campus_id === null ? null : $sites->get($ligne->campus_id);

            return [
                'nom' => $site === null ? MesureTrafic::from($ligne->event_type)->libelle() : ($site->institution->name ?? 'École supprimée'),
                'lieu' => $site === null ? null : (implode(' · ', array_filter([$site->label, $site->city])) ?: null),
                'adresse' => $site !== null && ! $site->trashed() && $site->publication === Publication::Publiee && $site->public_number ? $site->adressePublique().'/' : null,
                'vues' => (int) $ligne->vues,
            ];
        });
    }

    /** @return Collection<int, array{mots: string, fois: int}> */
    private function recherches(CarbonImmutable $debut, CarbonImmutable $fin, bool $trouve): Collection
    {
        return DB::table('public_search_daily')->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])->where('found', $trouve)
            ->groupBy('words', 'other_words')->selectRaw('words, other_words, sum(hits)::bigint as fois')->orderByDesc('fois')->orderBy('words')->orderBy('other_words')->limit(self::LISTE)->get()
            ->map(fn (object $ligne): array => ['mots' => self::enMots((string) $ligne->words, (bool) $ligne->other_words), 'fois' => (int) $ligne->fois]);
    }

    private static function enMots(string $mots, bool $autres): string
    {
        return $mots === '' ? 'Des mots que l’annuaire ne connaît pas' : $mots.($autres ? ' · et d’autres mots' : '');
    }

    public static function enNombre(int $nombre): string
    {
        return number_format($nombre, 0, ',', "\u{A0}");
    }

    public static function enVues(int $nombre): string
    {
        return self::enNombre($nombre).($nombre < 2 ? ' page vue' : ' pages vues');
    }
}
