<?php

namespace App\Actions\Trafic;

use App\Enums\MesureTrafic;
use App\Models\Campus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ClicsFiche
{
    public const RUBRIQUES = [
        'cours' => 'Niveaux et formations', 'frais' => 'Frais', 'inscriptions' => 'Inscription',
        'classes' => 'Places', 'photos' => 'Photos', 'lieu' => 'Adresse', 'sites' => 'Autres sites',
    ];

    public const CONTACTS = [
        'telephone' => 'Téléphone', 'whatsapp' => 'WhatsApp', 'question' => 'Poser une question',
        'itineraire' => 'Itinéraire', 'site_web' => 'Site web', 'facebook' => 'Facebook',
    ];

    /** @return array{vues: int, partages: int, contacts: int, details: array<string, array<string, int>>} */
    public function pourDirection(Campus $site): array
    {
        $jour = CarbonImmutable::now('Africa/Brazzaville')->startOfDay();
        $debut = $jour->subDays(30);
        $fin = $jour->subDay();
        $totaux = DB::table('public_traffic_daily')->where('campus_id', $site->id)
            ->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])
            ->groupBy('event_type')->selectRaw('event_type, sum(hits) as total')->pluck('total', 'event_type');

        return [
            'vues' => (int) $totaux->get(MesureTrafic::VisiteFiche->value, 0),
            'partages' => (int) $totaux->get(MesureTrafic::PartageFiche->value, 0),
            'contacts' => (int) $totaux->get(MesureTrafic::ClicContact->value, 0),
            'details' => $this->details($debut, $fin, $site),
        ];
    }

    /** @return array<string, array<string, int>> */
    public function details(CarbonImmutable $debut, CarbonImmutable $fin, ?Campus $site = null): array
    {
        $lignes = DB::table('public_interest_daily')
            ->when($site !== null, fn ($requete) => $requete->where('campus_id', $site?->id))
            ->whereBetween('day', [$debut->toDateString(), $fin->toDateString()])
            ->selectRaw('target, sum(hits) as total')->groupBy('target')->orderByDesc('total')->orderBy('target')->get();

        $groupes = [];
        foreach (['Rubriques choisies dans le menu' => self::RUBRIQUES, 'Moyens de contact et itinéraire' => self::CONTACTS] as $titre => $noms) {
            foreach ($lignes as $ligne) {
                if (isset($noms[$ligne->target])) {
                    $groupes[$titre][$noms[$ligne->target]] = (int) $ligne->total;
                }
            }
        }

        return $groupes;
    }
}
