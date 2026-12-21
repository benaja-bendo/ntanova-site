<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\Enseignement;
use Illuminate\Support\Arr;

final class OffresPubliques
{
    /** @param array<string,string> $choix
     * @param  array<string,string>  $classesAccord
     * @return array<string,mixed>
     */
    public function handle(Campus $site, array $choix, array $classesAccord = []): array
    {
        $renseignements = RenseignementsPublics::lire($site);
        $renseignements['classes'] += $classesAccord;
        $cycles = array_intersect_key(Enseignement::CYCLES, array_flip($site->cycles->pluck('cycle')->all()));
        $formations = $site->programs->whereIn('cycle', array_keys($cycles));
        $frais = $site->fees;
        $jour = now('Africa/Brazzaville')->toDateString();
        $sessions = [];
        foreach ($formations as $formation) {
            $sessions[$formation->public_code] = collect($formation->sessions ?? [])
                ->filter(fn (array $groupe) => ! empty($groupe['code']) && (! filled($groupe['ends_on'] ?? null) || $groupe['ends_on'] >= $jour))
                ->keyBy('code');
        }

        $offre = isset($choix['formation']) ? $formations->firstWhere('public_code', $choix['formation']) : null;
        $groupe = $offre && isset($choix['groupe']) ? $sessions[$offre->public_code]->get($choix['groupe']) : null;
        $classe = $cycles[$choix['classe'] ?? ''] ?? $renseignements['classes'][$choix['classe'] ?? ''] ?? null;
        $indisponible = (isset($choix['formation']) && ! $offre) || (isset($choix['groupe']) && ! $groupe)
            || (isset($choix['classe']) && (! $classe || $offre));
        $selection = $indisponible ? '' : Arr::query($choix);
        $detail = $offre && ! $indisponible ? $offre : null;
        $groupes = $formations->groupBy(fn (CampusProgram $item) => $item->domain_name ?: $cycles[$item->cycle]);

        return $renseignements + compact('cycles', 'formations', 'groupes', 'sessions', 'frais', 'classe', 'indisponible', 'detail', 'groupe', 'selection');
    }
}
