<?php

namespace App\Actions\Recherche;

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Support\Enseignement;
use Illuminate\Database\Query\Builder;

final class Suggerer
{
    /** @return list<array{valeur:string, detail:string}> */
    public function pour(string $champ, string $saisie): array
    {
        $terme = TexteRecherche::normaliser($saisie);
        $sites = Campus::query()->publiques();

        if ($champ === 'ou') {
            $lieux = [];
            foreach (['city' => 'Ville', 'district' => 'Arrondissement', 'neighbourhood' => 'Quartier'] as $colonne => $detail) {
                $valeur = match ($colonne) {
                    'city' => 'city',
                    'district' => "concat_ws(', ', district, city)",
                    default => "concat_ws(', ', neighbourhood, district, city)",
                };
                $base = (clone $sites)->whereNotNull($colonne)->toBase();
                array_push($lieux, ...$this->proposer($base, $terme, $colonne, $valeur, $detail, 120));
            }

            return array_slice($lieux, 0, 8);
        }

        $ids = $sites->select('id');
        $cycles = CampusCycle::query()->actifs()->whereIn('campus_id', $ids)->distinct()->pluck('cycle')->all();
        $choix = [];
        foreach (array_intersect_key(Enseignement::CYCLES, array_flip($cycles)) as $code => $nom) {
            if ($code !== 'autre_formation' && str_starts_with(TexteRecherche::normaliser($nom), $terme)) {
                $choix[] = ['valeur' => $nom, 'detail' => 'Niveau'];
            }
        }
        $cours = CampusProgram::query()->actifs()->whereIn('campus_id', $ids)->toBase();
        $ecoles = Campus::query()->publiques()->join('institutions', 'institutions.id', '=', 'campuses.institution_id')->toBase();
        $options = $this->proposer($cours, $terme, 'title', 'title', 'Formation', 100);
        $noms = $this->proposer($ecoles, $terme, 'institutions.name', 'institutions.name', 'École', 100);

        return [...array_slice($choix, 0, 4), ...$options, ...$noms];
    }

    /**
     * Seules les expressions de colonnes ci-dessus entrent dans le SQL. Les mots restent liés.
     *
     * @return list<array{valeur:string, detail:string}>
     */
    private function proposer(Builder $base, string $terme, string $colonne, string $valeur, string $detail, int $limite): array
    {
        foreach (array_filter(explode(' ', $terme), filled(...)) as $mot) {
            $base->whereRaw("strpos(' ' || ".TexteRecherche::sql($colonne).', ?) > 0', [' '.$mot]);
        }

        return $base->selectRaw("distinct {$valeur} as suggestion")
            ->whereRaw("length(trim({$colonne})) > 0 and length({$valeur}) <= ?", [$limite])
            ->orderBy('suggestion')->limit(4)->get()
            ->map(fn ($ligne) => ['valeur' => $ligne->suggestion, 'detail' => $detail])->all();
    }
}
