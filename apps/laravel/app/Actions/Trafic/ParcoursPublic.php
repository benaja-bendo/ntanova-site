<?php

namespace App\Actions\Trafic;

use App\Enums\MesureTrafic;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ParcoursPublic
{
    private const ETAPES = [
        'accueil' => 'Accueil', 'annuaire' => 'Annuaire', 'recherche' => 'Recherche',
        'carte' => 'Carte', 'fiche' => 'Page d’école', 'lieu' => 'Ville ou quartier',
        'rubrique' => 'Choix d’une rubrique', 'contact' => 'Clic de contact', 'partage' => 'Partage',
    ];

    public static function etape(Request $request): ?string
    {
        return match ($request->route()?->getName()) {
            'accueil' => 'accueil',
            'villes', 'lieu' => 'lieu',
            'annuaire.fiche' => 'fiche',
            'annuaire' => match ($request->attributes->get('mesure_trafic')[0] ?? null) {
                MesureTrafic::VisiteCarte => 'carte',
                MesureTrafic::Recherche => 'recherche',
                MesureTrafic::VisiteAnnuaire => 'annuaire',
                default => null,
            },
            default => null,
        };
    }

    /** Le passage est global. Aucun lien avec un compte, une école ou une autre paire. */
    public function compter(Request $request): bool
    {
        $de = $request->input('depuis');
        $vers = $request->input('vers');
        if ($request->input('accord') !== 'oui' || $request->except(['evenement', 'accord', 'depuis', 'vers']) !== []
            || ! is_string($de) || ! is_string($vers) || $de === $vers || ! isset(self::ETAPES[$de], self::ETAPES[$vers])) {
            return false;
        }
        if (! CompterTrafic::estAutomate($request)) {
            DB::statement(
                'insert into public_transitions_daily (day, previous_step, next_step, hits) values (?, ?, ?, 1) on conflict (day, previous_step, next_step) do update set hits = public_transitions_daily.hits + 1',
                [now('Africa/Brazzaville')->toDateString(), $de, $vers],
            );
        }

        return true;
    }

    /** @return array<string, int> */
    public function lire(CarbonImmutable $debut, CarbonImmutable $fin): array
    {
        $lignes = DB::table('public_transitions_daily')->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])
            ->selectRaw('previous_step, next_step, sum(hits) as total')->groupBy('previous_step', 'next_step')
            ->orderByDesc('total')->orderBy('previous_step')->orderBy('next_step')->get();

        $passages = [];
        foreach ($lignes as $ligne) {
            $passages[self::ETAPES[$ligne->previous_step].' → '.self::ETAPES[$ligne->next_step]] = (int) $ligne->total;
        }

        return $passages;
    }
}
