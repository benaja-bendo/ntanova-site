<?php

namespace App\Actions\Recherche;

/**
 * Où écrire les noms de villes sur le dessin de l'accueil : chaque nom dans son cartouche, relié à son point par un
 * trait. Aucun cartouche n'en couvre un autre, ni le point d'une ville, ni un trait, et aucun trait n'en croise un autre.
 *
 * Tout est dans les unités du dessin (son viewBox) : le résultat ne dépend pas de la largeur de l'écran.
 *
 * @phpstan-type Point array{x:float,y:float,ville:array<string,mixed>}
 * @phpstan-type Boite array{float,float,float,float}
 * @phpstan-type Pose array{x:float,y:float,ville:array<string,mixed>,cartouche:array{x:float,y:float,largeur:float,hauteur:float}}
 */
final class PlacerLesNoms
{
    /** Le viewBox : x, y, largeur, hauteur. La marge autour du pays reçoit les cartouches. */
    public const VUE = [-12, 8, 482, 530];

    private const HAUTEUR = 44.0;

    /** Le milieu du pays dessiné : un nom s'écarte d'abord vers l'extérieur. */
    private const MILIEU = [245, 290];

    private const DISTANCES = [62, 86, 112, 140];

    /** En degrés, autour de la direction qui s'éloigne du milieu. */
    private const ECARTS = [0, 35, -35, 70, -70, 110, -110, 150, -150, 180];

    private const RAYON_POINT = 8;

    /**
     * De la ville la plus fournie à la moins fournie : chacune prend la première place libre. Sinon elle ne paraît pas
     * dans le dessin ; la liste des villes la donne toujours.
     *
     * @param  list<Point>  $villes
     * @return list<Pose>
     */
    public function placer(array $villes, int $maximum = 8): array
    {
        $posees = [];
        foreach ($villes as $ville) {
            if (count($posees) >= $maximum) {
                break;
            }
            if ($cartouche = $this->premiereLibre($ville, $villes, $posees)) {
                $posees[] = $ville + ['cartouche' => $cartouche];
            }
        }

        return $posees;
    }

    /**
     * @param  Point  $ville
     * @param  list<Point>  $toutes
     * @param  list<Pose>  $posees
     * @return array{x:float,y:float,largeur:float,hauteur:float}|null
     */
    private function premiereLibre(array $ville, array $toutes, array $posees): ?array
    {
        $largeur = max(78.0, mb_strlen((string) $ville['ville']['nom']) * 12.3 + 24);
        $vers = rad2deg(atan2($ville['y'] - self::MILIEU[1], $ville['x'] - self::MILIEU[0]));
        foreach (self::DISTANCES as $distance) {
            foreach (self::ECARTS as $ecart) {
                $angle = deg2rad($vers + $ecart);
                $x = round($ville['x'] + cos($angle) * $distance, 1);
                $y = round($ville['y'] + sin($angle) * $distance, 1);
                $cartouche = ['x' => $x, 'y' => $y, 'largeur' => $largeur, 'hauteur' => self::HAUTEUR];
                if ($this->libre($ville, $cartouche, $toutes, $posees)) {
                    return $cartouche;
                }
            }
        }

        return null;
    }

    /**
     * @param  Point  $ville
     * @param  array{x:float,y:float,largeur:float,hauteur:float}  $cartouche
     * @param  list<Point>  $toutes
     * @param  list<Pose>  $posees
     */
    private function libre(array $ville, array $cartouche, array $toutes, array $posees): bool
    {
        $boite = $this->boite($cartouche);
        [$gauche, $haut, $large, $grand] = self::VUE;
        if ($boite[0] < $gauche || $boite[1] < $haut || $boite[2] > $gauche + $large || $boite[3] > $haut + $grand) {
            return false;
        }
        $trait = [[$ville['x'], $ville['y']], [$cartouche['x'], $cartouche['y']]];
        foreach ($toutes as $autre) {
            if ($this->seTouchent($boite, $this->point($autre))) {
                return false;
            }
        }
        foreach ($posees as $autre) {
            $sienne = $this->boite($autre['cartouche']);
            $sien = [[$autre['x'], $autre['y']], [$autre['cartouche']['x'], $autre['cartouche']['y']]];
            if ($this->seTouchent($boite, $sienne) || $this->traverse($trait, $sienne)
                || $this->traverse($sien, $boite) || $this->croisent($trait, $sien)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Le cartouche, avec l'air qui le sépare de ses voisins.
     *
     * @param  array{x:float,y:float,largeur:float,hauteur:float}  $c
     * @return Boite
     */
    private function boite(array $c): array
    {
        return [$c['x'] - $c['largeur'] / 2 - 3, $c['y'] - $c['hauteur'] / 2 - 3, $c['x'] + $c['largeur'] / 2 + 3, $c['y'] + $c['hauteur'] / 2 + 3];
    }

    /**
     * @param  Point  $ville
     * @return Boite
     */
    private function point(array $ville): array
    {
        return [$ville['x'] - self::RAYON_POINT, $ville['y'] - self::RAYON_POINT, $ville['x'] + self::RAYON_POINT, $ville['y'] + self::RAYON_POINT];
    }

    /**
     * @param  Boite  $a
     * @param  Boite  $b
     */
    private function seTouchent(array $a, array $b): bool
    {
        return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
    }

    /**
     * Le trait passe sur la boîte : un de ses bouts est dedans, ou il coupe l'une de ses diagonales.
     *
     * @param  array{array{float,float},array{float,float}}  $trait
     * @param  Boite  $b
     */
    private function traverse(array $trait, array $b): bool
    {
        foreach ($trait as [$x, $y]) {
            if ($x > $b[0] && $x < $b[2] && $y > $b[1] && $y < $b[3]) {
                return true;
            }
        }

        return $this->croisent($trait, [[$b[0], $b[1]], [$b[2], $b[3]]]) || $this->croisent($trait, [[$b[0], $b[3]], [$b[2], $b[1]]]);
    }

    /**
     * @param  array{array{float,float},array{float,float}}  $a
     * @param  array{array{float,float},array{float,float}}  $b
     */
    private function croisent(array $a, array $b): bool
    {
        $sens = fn (array $p, array $q, array $r): int => (($q[0] - $p[0]) * ($r[1] - $p[1])) <=> (($q[1] - $p[1]) * ($r[0] - $p[0]));

        return $sens($a[0], $a[1], $b[0]) * $sens($a[0], $a[1], $b[1]) < 0
            && $sens($b[0], $b[1], $a[0]) * $sens($b[0], $b[1], $a[1]) < 0;
    }
}
