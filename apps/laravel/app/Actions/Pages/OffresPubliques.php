<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Support\Enseignement;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

final class OffresPubliques
{
    /**
     * Les groupes que la page montre : un groupe terminé n'y figure plus.
     *
     * @return Collection<array-key,array<string,mixed>>
     */
    public static function groupes(CampusProgram $formation): Collection
    {
        return collect($formation->sessions ?? [])->filter(self::enCours(...))->keyBy('code');
    }

    /** @param array<string,mixed> $groupe */
    private static function enCours(array $groupe): bool
    {
        return ! empty($groupe['code'])
            && (! filled($groupe['ends_on'] ?? null) || $groupe['ends_on'] >= now('Africa/Brazzaville')->toDateString());
    }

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
        $sessions = [];
        foreach ($formations as $formation) {
            $sessions[$formation->public_code] = self::groupes($formation);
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
