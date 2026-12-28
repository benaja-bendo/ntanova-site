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
    private const NIVEAUX = [2 => 'ville', 3 => 'arrondissement', 4 => 'quartier'];

    /** Pas d’itinéraire sur l’accueil. Les moyennes ne servent qu’à poser les pastilles du dessin.
     * @return array<string,Lieu>
     */
    public function tous(): array
    {
        $lieux = $chemins = [];
        foreach (GeoDivision::query()->where('level', '>=', 2)->orderBy('level')->orderBy('name')->get() as $division) {
            $parent = $chemins[$division->parent_id] ?? '';
            if ($division->level > 2 && ! $parent) {
                continue;
            }
            $chemins[$division->id] = $this->ajouter($lieux, $parent, $division->name, $division->slug, self::NIVEAUX[$division->level]);
        }
        $groupes = Campus::query()->publiques()->select(['division_id', 'city', 'district'])
            ->selectRaw('count(*) as total, count(*) filter (where latitude is not null and longitude is not null) as situes')
            ->selectRaw('sum(latitude) filter (where longitude is not null) as latitude, sum(longitude) filter (where latitude is not null) as longitude')
            ->groupBy('division_id', 'city', 'district')->toBase()->get();
        foreach ($groupes as $groupe) {
            $chemin = $chemins[$groupe->division_id] ?? '';
            if (! $chemin && filled($groupe->city)) {
                $chemin = $this->ajouter($lieux, '', $groupe->city, Str::slug($groupe->city), 'ville');
                if ($chemin && filled($groupe->district)) {
                    $chemin = $this->ajouter($lieux, $chemin, $groupe->district, Str::slug($groupe->district), 'arrondissement');
                }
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
            if (! $n = $ville['situes']) {
                continue;
            }
            // Le contour dessiné compte 50 unités par degré, à partir de 10,4° est et 4,3° nord.
            $x = round(($ville['longitude'] / $n - 10.4) * 50, 1);
            $y = round((4.3 - $ville['latitude'] / $n) * 50, 1);
            if ($x < 0 || $x > 455 || $y < 0 || $y > 510) {
                continue;
            }
            $points[] = ['x' => $x, 'y' => $y, 'ville' => $ville];
        }

        return (new PlacerLesNoms)->placer($points);
    }
}
