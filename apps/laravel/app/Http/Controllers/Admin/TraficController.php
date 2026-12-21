<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MesureTrafic;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TraficController extends Controller
{
    private const PERIODES = [7, 30, 90];

    public function __invoke(Request $request): View
    {
        $champs = $request->validate([
            'periode' => 'nullable|integer|in:7,30,90',
        ]);
        $periode = (int) ($champs['periode'] ?? 30);
        $fin = now('Africa/Brazzaville')->startOfDay();
        $debut = $fin->copy()->subDays($periode - 1);
        $debutSql = $debut->toDateString();

        $brutTypes = DB::table('public_traffic_daily')
            ->where('day', '>=', $debutSql)
            ->groupBy('event_type')
            ->selectRaw('event_type, sum(hits)::bigint as total')
            ->pluck('total', 'event_type')
            ->all();

        $totauxParType = [];
        $visitesTotales = 0;
        foreach (MesureTrafic::cases() as $cas) {
            $compte = (int) ($brutTypes[$cas->value] ?? 0);
            $totauxParType[$cas->value] = ['cas' => $cas, 'total' => $compte];
            if ($cas->estVisite()) {
                $visitesTotales += $compte;
            }
        }

        $synthese = [
            'visites' => $visitesTotales,
            'fiches' => $totauxParType[MesureTrafic::VisiteFiche->value]['total'],
            'recherches' => $totauxParType[MesureTrafic::Recherche->value]['total'],
            'cartes' => $totauxParType[MesureTrafic::VisiteCarte->value]['total'],
            'partages' => $totauxParType[MesureTrafic::PartageFiche->value]['total'],
            'contacts' => $totauxParType[MesureTrafic::ClicContact->value]['total'],
        ];

        $typesVisiteSql = implode(',', array_map(
            static fn (MesureTrafic $cas): string => "'".$cas->value."'",
            array_filter(MesureTrafic::cases(), static fn (MesureTrafic $cas): bool => $cas->estVisite()),
        ));

        $parJour = DB::table('public_traffic_daily')
            ->where('day', '>=', $debutSql)
            ->groupBy('day')
            ->orderByDesc('day')
            ->limit(31)
            ->selectRaw("day,
                sum(case when event_type in ({$typesVisiteSql}) then hits else 0 end)::bigint as visites,
                sum(case when event_type = 'visite_fiche' then hits else 0 end)::bigint as fiches,
                sum(case when event_type = 'recherche' then hits else 0 end)::bigint as recherches,
                sum(case when event_type = 'partage_fiche' then hits else 0 end)::bigint as partages,
                sum(case when event_type = 'clic_contact' then hits else 0 end)::bigint as contacts")
            ->get();

        $topSites = DB::table('public_traffic_daily as t')
            ->join('campuses as c', 't.campus_id', '=', 'c.id')
            ->join('institutions as i', 'c.institution_id', '=', 'i.id')
            ->where('t.day', '>=', $debutSql)
            ->whereNotNull('t.campus_id')
            ->groupBy('c.id', 'c.public_number', 'c.public_slug', 'c.label', 'c.city', 'c.publication', 'i.name')
            ->selectRaw("c.public_number, c.public_slug, c.label, c.city, c.publication, i.name as nom,
                sum(case when t.event_type = 'visite_fiche' then t.hits else 0 end)::bigint as visites,
                sum(case when t.event_type = 'partage_fiche' then t.hits else 0 end)::bigint as partages,
                sum(case when t.event_type = 'clic_contact' then t.hits else 0 end)::bigint as contacts")
            ->orderByDesc('visites')
            ->orderByDesc('contacts')
            ->orderBy('c.public_number')
            ->limit(20)
            ->get();

        return view('admin.trafic', [
            'periode' => $periode,
            'periodes' => self::PERIODES,
            'debut' => $debut,
            'fin' => $fin,
            'synthese' => $synthese,
            'totauxParType' => $totauxParType,
            'parJour' => $parJour,
            'topSites' => $topSites,
        ]);
    }
}
