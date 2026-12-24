<?php

namespace App\Actions\Recherche;

/**
 * Où écrire les noms de villes sur le dessin de l'accueil, pour qu'aucun n'en couvre un autre. Placement repris de
 * `src/modele/carte-accueil.ts`, avec les points des villes comptés parmi les obstacles.
 *
 * Tout est en pourcentage du dessin, mesuré au plus étroit où les noms paraissent (environ 300 px de large).
 */
final class PlacerLesNoms
{
    /** Demi-largeur et demi-hauteur d'un point. */
    private const POINT_X = 2.7;

    private const POINT_Y = 2.4;

    private const HAUTEUR = 8.2;

    /** La place du dessin de la famille, en grand écran puis en écran moyen (`accueil.css`). */
    private const FAMILLE = [[57.0, 53.0, 100.0, 99.0], [55.0, 40.0, 98.0, 86.0]];

    /**
     * De la ville la plus fournie à la moins fournie : chacune prend la première place libre, quitte à déplacer une
     * ville déjà posée. Sinon elle ne paraît pas dans le dessin ; la liste des villes la donne toujours.
     *
     * @param  list<array{x:float,y:float,ville:array<string,mixed>}>  $villes
     * @return list<array{x:float,y:float,ville:array<string,mixed>,place:string}>
     */
    public function placer(array $villes, int $maximum = 5): array
    {
        $posees = [];
        foreach ($villes as $ville) {
            if (count($posees) >= $maximum) {
                break;
            }
            if (array_any($posees, fn (array $autre): bool => $this->seTouchent($this->point($ville), $this->point($autre)))) {
                continue;
            }
            $place = $this->premiereLibre($ville, $posees);
            if ($place !== null) {
                $posees[] = $ville + ['place' => $place];

                continue;
            }
            foreach (array_reverse(array_keys($posees)) as $rang) {
                $autres = $posees;
                unset($autres[$rang]);
                foreach ($this->essais($posees[$rang]) as $nouvelle) {
                    if ($nouvelle === $posees[$rang]['place'] || ! $this->libre($posees[$rang], $nouvelle, $autres)) {
                        continue;
                    }
                    $essai = $posees;
                    $essai[$rang]['place'] = $nouvelle;
                    if (($place = $this->premiereLibre($ville, $essai)) !== null) {
                        $posees = [...$essai, $ville + ['place' => $place]];

                        break 2;
                    }
                }
            }
        }

        return $posees;
    }

    /**
     * @param  array{x:float,y:float,ville:array<string,mixed>}  $ville
     * @param  array<int,array{x:float,y:float,ville:array<string,mixed>,place:string}>  $posees
     */
    private function premiereLibre(array $ville, array $posees): ?string
    {
        return array_find($this->essais($ville), fn (string $place): bool => $this->libre($ville, $place, $posees));
    }

    /**
     * De son côté d'abord : à droite à l'ouest du dessin, à gauche à l'est.
     *
     * @param  array{x:float}  $ville
     * @return list<string>
     */
    private function essais(array $ville): array
    {
        $cotes = $ville['x'] > 45 ? ['gauche', 'droite'] : ['droite', 'gauche'];

        return [
            "{$cotes[0]}-milieu", "{$cotes[0]}-haut", "{$cotes[0]}-bas",
            "{$cotes[1]}-milieu", "{$cotes[1]}-haut", "{$cotes[1]}-bas",
        ];
    }

    /**
     * @param  array{x:float,y:float,ville:array<string,mixed>}  $ville
     * @param  array<int,array{x:float,y:float,ville:array<string,mixed>,place:string}>  $posees
     */
    private function libre(array $ville, string $place, array $posees): bool
    {
        $nom = $this->nom($ville, $place);
        if ($nom[0] < 0 || $nom[1] < 0 || $nom[2] > 100 || $nom[3] > 100
            || array_any(self::FAMILLE, fn (array $famille): bool => $this->seTouchent($nom, $famille))) {
            return false;
        }

        return ! array_any($posees, function (array $autre) use ($ville, $nom): bool {
            $sien = $this->nom($autre, $autre['place']);

            return $this->seTouchent($nom, $sien) || $this->seTouchent($nom, $this->point($autre))
                || $this->seTouchent($this->point($ville), $sien);
        });
    }

    /**
     * @param  array{x:float,y:float}  $ville
     * @return array{float,float,float,float}
     */
    private function point(array $ville): array
    {
        return [$ville['x'] - self::POINT_X, $ville['y'] - self::POINT_Y, $ville['x'] + self::POINT_X, $ville['y'] + self::POINT_Y];
    }

    /**
     * La boîte du nom : sa largeur s'estime lettre par lettre, en Nunito Sans à 13,6 px.
     *
     * @param  array{x:float,y:float,ville:array<string,mixed>}  $ville
     * @return array{float,float,float,float}
     */
    private function nom(array $ville, string $place): array
    {
        [$cote, $hauteur] = explode('-', $place);
        $largeur = 0.0;
        foreach (mb_str_split((string) $ville['ville']['nom']) as $lettre) {
            $largeur += match (true) {
                str_contains('ijlftrI\'’- ', $lettre) => .34,
                str_contains('mwMW', $lettre) => .86,
                mb_strtoupper($lettre) === $lettre => .68,
                default => .55,
            };
        }
        $largeur = ($largeur * 13.6 + 12.8) / 298 * 100 + 1.5;
        $x = $cote === 'droite' ? $ville['x'] + 3.4 : $ville['x'] - 5.8 - $largeur;
        $y = match ($hauteur) {
            'haut' => $ville['y'] - 1.2 - self::HAUTEUR,
            'bas' => $ville['y'] + 1.2,
            default => $ville['y'] - self::HAUTEUR / 2,
        };

        return [$x, $y, $x + $largeur + 2.4, $y + self::HAUTEUR];
    }

    /**
     * @param  array{float,float,float,float}  $a
     * @param  array{float,float,float,float}  $b
     */
    private function seTouchent(array $a, array $b): bool
    {
        return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
    }
}
