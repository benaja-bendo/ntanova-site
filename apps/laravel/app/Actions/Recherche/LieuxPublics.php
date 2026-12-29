<?php

namespace App\Actions\Recherche;

use App\Models\Campus;
use App\Models\GeoDivision;
use Illuminate\Support\Str;

/** Les divisions de référence subsistent même après le retrait de leur dernière fiche.
 * @phpstan-type Lieu array{nom:string, chemin:string, lien:string, parents:array<string,string>, criteres:array<string,string>, total:int, situes:int, latitude:float,longitude:float}
 */
final class LieuxPublics
{
    private const NIVEAUX = [1 => 'departement', 2 => 'ville', 3 => 'arrondissement', 4 => 'quartier'];

    /**
     * Repères géographiques de secours (chefs-lieux et grandes villes du Congo-Brazzaville) utilisés
     * uniquement sur le dessin d’accueil lorsqu’une localité ou un département n’a pas encore de relevé GPS.
     * Ne remplace jamais la position d’une école.
     *
     * @var array<string,array{float,float}> [latitude, longitude]
     */
    private const COORDONNEES_CONGO = [
        'brazzaville' => [-4.27, 15.27],
        'pointe noire' => [-4.78, 11.86],
        'niari' => [-4.20, 12.67],
        'dolisie' => [-4.20, 12.67],
        'bouenza' => [-4.15, 13.55],
        'madingou' => [-4.15, 13.55],
        'nkayi' => [-4.18, 13.29],
        'pool' => [-4.36, 14.76],
        'kinkala' => [-4.36, 14.76],
        'kouilou' => [-4.63, 12.06],
        'hinda' => [-4.63, 12.06],
        'loango' => [-4.66, 11.81],
        'cuvette' => [-0.48, 15.90],
        'owando' => [-0.48, 15.90],
        'oyo' => [-1.17, 15.97],
        'nkeni alima' => [-1.88, 15.86],
        'gamboma' => [-1.88, 15.86],
        'likouala' => [1.62, 18.06],
        'impfondo' => [1.62, 18.06],
        'cuvette ouest' => [-0.87, 14.82],
        'ewo' => [-0.87, 14.82],
        'djoue lefini' => [-3.39, 15.53],
        'odziba' => [-3.39, 15.53],
        'lekoumou' => [-3.69, 13.35],
        'sibiti' => [-3.69, 13.35],
        'sangha' => [1.61, 16.05],
        'ouesso' => [1.61, 16.05],
        'plateaux' => [-2.54, 14.75],
        'djambala' => [-2.54, 14.75],
        'congo oubangui' => [-1.22, 16.80],
        'mossaka' => [-1.22, 16.80],
        'kintele' => [-4.14, 15.34],
        'tchiamba nzassi' => [-4.95, 12.08],
        'ile mbamou' => [-4.22, 15.42],
    ];

    /** Pas d’itinéraire sur l’accueil. Les moyennes ne servent qu’à poser les pastilles du dessin.
     * @return array<string,Lieu>
     */
    public function tous(): array
    {
        $lieux = $chemins = $departements = [];
        foreach (GeoDivision::query()->where('level', '>=', 1)->orderBy('level')->orderBy('name')->get() as $division) {
            if ($division->level === 1) {
                $departements[$division->id] = $division;

                continue;
            }
            $parent = $chemins[$division->parent_id] ?? '';
            if ($division->level > 2 && ! $parent) {
                continue;
            }
            $chemins[$division->id] = $this->ajouter($lieux, $parent, $division->name, $division->slug, self::NIVEAUX[$division->level]);
        }
        $groupes = Campus::query()->publiques()->select(['division_id', 'department', 'city', 'district'])
            ->selectRaw('count(*) as total, count(*) filter (where latitude is not null and longitude is not null) as situes')
            ->selectRaw('sum(latitude) filter (where longitude is not null) as latitude, sum(longitude) filter (where latitude is not null) as longitude')
            ->groupBy('division_id', 'department', 'city', 'district')->toBase()->get();
        foreach ($groupes as $groupe) {
            $chemin = $chemins[$groupe->division_id] ?? '';
            if (! $chemin && filled($groupe->city)) {
                $chemin = $this->ajouter($lieux, '', $groupe->city, Str::slug($groupe->city), 'ville');
                if ($chemin && filled($groupe->district)) {
                    $chemin = $this->ajouter($lieux, $chemin, $groupe->district, Str::slug($groupe->district), 'arrondissement');
                }
            }
            if (! $chemin && (filled($groupe->department) || isset($departements[$groupe->division_id]))) {
                $dept = $departements[$groupe->division_id] ?? null;
                $nomDept = $dept ? (string) $dept->name : (string) $groupe->department;
                $slugDept = $dept ? (string) $dept->slug : Str::slug($nomDept);
                $chemin = $this->ajouter($lieux, '', $nomDept, $slugDept, 'departement');
            }
            if (! $chemin) {
                continue;
            }
            foreach ([$chemin, ...array_keys($lieux[$chemin]['parents'])] as $cle) {
                $lieux[$cle]['total'] += (int) $groupe->total;
                $lieux[$cle]['situes'] += (int) $groupe->situes;
                $lieux[$cle]['latitude'] += (float) $groupe->latitude;
                $lieux[$cle]['longitude'] += (float) $groupe->longitude;
            }
        }
        uasort($lieux, fn ($a, $b) => $b['total'] <=> $a['total'] ?: $a['chemin'] <=> $b['chemin']);

        return $lieux;
    }

    /** @param array<string,Lieu> $lieux */
    private function ajouter(array &$lieux, string $parent, string $nom, string $slug, string $niveau): string
    {
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || ($parent && basename($parent) === $slug)) {
            return $parent;
        }
        $chemin = ltrim($parent.'/'.$slug, '/');
        if (! isset($lieux[$chemin])) {
            $parents = $parent ? [...$lieux[$parent]['parents'], $parent => $lieux[$parent]['nom']] : [];
            $criteres = [...($lieux[$parent]['criteres'] ?? []), $niveau => $nom];
            $lieux[$chemin] = ['nom' => $nom, 'chemin' => $chemin, 'lien' => '/ecoles/'.$chemin.'/', 'parents' => $parents, 'criteres' => $criteres,
                'total' => 0, 'situes' => 0, 'latitude' => 0.0, 'longitude' => 0.0];
        }

        return $chemin;
    }

    /** @param array<string,Lieu> $lieux
     * @return array<string,Lieu>
     */
    public function villes(array $lieux): array
    {
        return array_filter($lieux, fn ($lieu) => ! $lieu['parents'] && $lieu['total']);
    }

    /** @param array<string,Lieu> $villes
     * @return list<array<string,mixed>>
     */
    public function reperes(array $villes): array
    {
        $points = [];
        foreach ($villes as $ville) {
            if ($n = $ville['situes']) {
                $lat = $ville['latitude'] / $n;
                $lon = $ville['longitude'] / $n;
            } elseif ($repere = self::COORDONNEES_CONGO[TexteRecherche::normaliser($ville['nom'])] ?? null) {
                [$lat, $lon] = $repere;
            } else {
                continue;
            }
            // Le contour dessiné compte 50 unités par degré, à partir de 10,4° est et 4,3° nord.
            $x = round(($lon - 10.4) * 50, 1);
            $y = round((4.3 - $lat) * 50, 1);
            if ($x < 0 || $x > 455 || $y < 0 || $y > 510) {
                continue;
            }
            $points[] = ['x' => $x, 'y' => $y, 'ville' => $ville];
        }

        return (new PlacerLesNoms)->placer($points);
    }
}
