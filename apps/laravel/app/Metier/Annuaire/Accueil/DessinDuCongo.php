<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

use App\Metier\Annuaire\FichePublique;

/**
 * Le Congo-Brazzaville en points, et un point jaune là où au moins une école publiée a sa fiche (src/modele/carte-accueil.ts).
 * Une illustration, pas une carte : le contour, tracé à la main, est assez précis pour un dessin, jamais pour un calcul.
 */
final class DessinDuCongo
{
    /** Le contour du pays (longitude, latitude), d'après le dessin du canevas. */
    private const array CONTOUR = [
        [11.13, -3.95], [11.2, -3.6], [11.5, -3.3], [11.6, -3.0], [11.75, -2.7], [12.0, -2.4], [12.3, -2.25],
        [12.6, -1.95], [12.9, -2.05], [13.1, -2.4], [13.7, -2.35], [14.1, -2.45], [14.5, -2.0], [14.5, -1.2],
        [14.45, -0.5], [14.4, 0.2], [14.3, 0.6], [14.3, 1.1], [14.15, 1.38], [13.25, 1.25], [13.25, 2.17],
        [14.5, 2.15], [15.0, 2.05], [15.3, 1.95], [15.7, 1.8], [16.05, 1.61], [16.15, 1.9], [16.2, 2.22],
        [16.5, 2.9], [16.6, 3.45], [17.0, 3.55], [17.5, 3.65], [18.2, 3.6], [18.62, 3.48], [18.55, 3.1],
        [18.35, 2.6], [18.07, 2.04], [18.07, 1.62], [17.95, 1.0], [17.8, 0.5], [17.75, -0.1], [17.65, -0.55],
        [17.2, -1.0], [16.8, -1.25], [16.45, -1.75], [16.22, -2.15], [16.2, -2.6], [16.18, -3.18], [15.9, -3.55],
        [15.6, -4.02], [15.45, -4.15], [15.28, -4.3], [15.05, -4.55], [14.8, -4.75], [14.45, -4.9], [14.0, -4.82],
        [13.5, -4.78], [13.08, -4.65], [12.85, -4.42], [12.55, -4.45], [12.25, -4.8], [12.03, -5.02],
        [11.86, -4.78], [11.65, -4.55], [11.4, -4.25], [11.13, -3.95],
    ];

    /** Le cadre du dessin : de 10,95° à 18,8° de longitude, de 3,8° à −5,2° de latitude, 58 unités par degré. */
    private const float LON_OUEST = 10.95;

    private const float LON_EST = 18.8;

    private const float LAT_NORD = 3.8;

    private const float LAT_SUD = -5.2;

    private const int ECHELLE = 58;

    /** Un point tous les 0,16° (environ 18 km) : la trame du dessin. */
    private const float PAS_DEGRES = 0.16;

    /** La marge autour du pays, pour les halos des villes du bord (Pointe-Noire). */
    private const int MARGE = 36;

    private const float RAYON = 2.3;

    /** La boîte d'une étiquette, en pourcentage du dessin (le nom et le nombre sur deux lignes). */
    private const int ETIQUETTE_L = 27;

    private const int ETIQUETTE_H = 10;

    /** Le coin bas-droit est pris par la famille : une étiquette à droite au-delà de 45 % passe à gauche. */
    private const int DROITE_LIBRE_JUSQUA = 45;

    /** La place de la famille (38 % de la largeur, en bas à droite) : aucune étiquette ne s'y pose. */
    private const array FAMILLE = [60, 58, 100, 100];

    /**
     * @param  list<VilleDeLAccueil>  $villes
     * @param  list<FichePublique>  $fiches
     */
    public static function depuis(array $villes, array $fiches): CarteDeLAccueil
    {
        $largeur = (self::LON_EST - self::LON_OUEST) * self::ECHELLE;
        $hauteur = (self::LAT_NORD - self::LAT_SUD) * self::ECHELLE;
        $boite = [(float) -self::MARGE, (float) -self::MARGE, $largeur + 2 * self::MARGE, $hauteur + 2 * self::MARGE];
        $pas = self::PAS_DEGRES * self::ECHELLE;
        $cases = [];
        $etiquettes = [];

        foreach ($villes as $ville) {
            $situees = array_values(array_filter($fiches, fn (FichePublique $fiche) => $fiche->villeSlug === $ville->slug
                && $fiche->latitude !== null && $fiche->longitude !== null
                && $fiche->longitude >= self::LON_OUEST && $fiche->longitude <= self::LON_EST
                && $fiche->latitude <= self::LAT_NORD && $fiche->latitude >= self::LAT_SUD));
            foreach ($situees as $fiche) {
                $i = self::arrondiEntier(((float) $fiche->longitude - self::LON_OUEST) / self::PAS_DEGRES);
                $j = self::arrondiEntier((self::LAT_NORD - (float) $fiche->latitude) / self::PAS_DEGRES);
                $cases["{$i}:{$j}"] ??= ['i' => $i, 'j' => $j, 'n' => 0];
                $cases["{$i}:{$j}"]['n']++;
            }
            if ($situees === []) {
                continue;
            }
            $lon = array_sum(array_map(fn (FichePublique $fiche) => (float) $fiche->longitude, $situees)) / count($situees);
            $lat = array_sum(array_map(fn (FichePublique $fiche) => (float) $fiche->latitude, $situees)) / count($situees);
            [$x, $y] = self::projeter($lon, $lat);
            $etiquettes[] = [
                'nom' => $ville->nom, 'slug' => $ville->slug, 'total' => $ville->total,
                'x' => self::arrondi($x), 'y' => self::arrondi($y),
                'gauche' => self::arrondi(($x - $boite[0]) / $boite[2] * 100),
                'haut' => self::arrondi(($y - $boite[1]) / $boite[3] * 100),
            ];
        }

        usort($cases, fn (array $a, array $b) => $a['j'] <=> $b['j'] ?: $a['i'] <=> $b['i']);
        $points = array_map(fn (array $case) => new PointJaune(
            self::arrondi($case['i'] * $pas),
            self::arrondi($case['j'] * $pas),
            self::arrondi(self::RAYON * ($case['n'] === 1 ? 1.5 : ($case['n'] < 6 ? 1.85 : 2.3))),
        ), $cases);

        usort($etiquettes, fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: strcmp($a['nom'], $b['nom']));
        $contour = implode(' ', array_map(function (array $point): string {
            [$x, $y] = self::projeter($point[0], $point[1]);

            return CarteDeLAccueil::nombre(self::arrondi($x)).','.CarteDeLAccueil::nombre(self::arrondi($y));
        }, self::CONTOUR));

        return new CarteDeLAccueil($boite, $contour, self::arrondi($pas), self::RAYON, $points, self::placer($etiquettes));
    }

    /**
     * Les étiquettes, de la ville la plus fournie à la moins fournie : chacune prend la première place libre. Sinon, une
     * étiquette déjà posée peut changer de place pour lui en faire une ; à défaut, la ville garde son point sans étiquette.
     *
     * @param  list<array{nom: string, slug: string, total: int, x: float, y: float, gauche: float, haut: float}>  $villes
     * @return list<VilleDuDessin>
     */
    private static function placer(array $villes): array
    {
        // Les étiquettes déjà posées et leur place, au même rang : une place peut changer pour en libérer une autre.
        $posees = [];
        $places = [];
        foreach ($villes as $ville) {
            $place = self::premiere(self::essaisDe($ville['gauche']), fn (string $essai) => self::libre($ville, $essai, $posees, $places));
            if ($place !== null) {
                $posees[] = $ville;
                $places[] = $place;

                continue;
            }
            foreach (array_reverse(array_keys($posees)) as $rang) {
                foreach (self::essaisDe($posees[$rang]['gauche']) as $autre) {
                    if ($autre === $places[$rang] || ! self::libre($posees[$rang], $autre, $posees, $places, $rang)) {
                        continue;
                    }
                    $avant = $places[$rang];
                    $places[$rang] = $autre;
                    $sienne = self::premiere(self::essaisDe($ville['gauche']), fn (string $essai) => self::libre($ville, $essai, $posees, $places));
                    if ($sienne !== null) {
                        $posees[] = $ville;
                        $places[] = $sienne;
                        break 2;
                    }
                    $places[$rang] = $avant;
                }
            }
        }

        $resultat = [];
        foreach ($posees as $rang => $ville) {
            $resultat[] = new VilleDuDessin(
                $ville['nom'], $ville['slug'], $ville['total'], $ville['x'], $ville['y'], $ville['gauche'], $ville['haut'], $places[$rang],
            );
        }

        return $resultat;
    }

    /**
     * La place convient si l'étiquette reste dans le dessin et ne couvre aucune étiquette déjà posée, sauf celle du rang `$sauf`.
     *
     * @param  array{nom: string, slug: string, total: int, x: float, y: float, gauche: float, haut: float}  $ville
     * @param  list<array{nom: string, slug: string, total: int, x: float, y: float, gauche: float, haut: float}>  $posees
     * @param  array<int, string>  $places
     */
    private static function libre(array $ville, string $place, array $posees, array $places, ?int $sauf = null): bool
    {
        $boite = self::boiteDe($ville['gauche'], $ville['haut'], $place);
        if (! self::dansLeDessin($boite)) {
            return false;
        }
        foreach ($posees as $rang => $deja) {
            if ($rang !== $sauf && self::seCouvrent(self::boiteDe($deja['gauche'], $deja['haut'], $places[$rang]), $boite)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $essais
     * @param  callable(string): bool  $convient
     */
    private static function premiere(array $essais, callable $convient): ?string
    {
        foreach ($essais as $essai) {
            if ($convient($essai)) {
                return $essai;
            }
        }

        return null;
    }

    /** @return list<string> Les places à essayer : de son côté d'abord (à droite à l'ouest du dessin, à gauche à l'est). */
    private static function essaisDe(float $gauche): array
    {
        $cote = $gauche > self::DROITE_LIBRE_JUSQUA ? 'gauche' : 'droite';
        $autre = $cote === 'droite' ? 'gauche' : 'droite';

        return ["{$cote}-milieu", "{$cote}-haut", "{$cote}-bas", "{$autre}-milieu", "{$autre}-haut", "{$autre}-bas"];
    }

    /** @return array{float, float, float, float} */
    private static function boiteDe(float $gauche, float $haut, string $place): array
    {
        [$cote, $hauteur] = explode('-', $place);
        $x0 = $cote === 'droite' ? $gauche + 2 : $gauche - 2 - self::ETIQUETTE_L;
        $y0 = match ($hauteur) {
            'milieu' => $haut - self::ETIQUETTE_H / 2,
            'haut' => $haut - 2 - self::ETIQUETTE_H,
            default => $haut + 2,
        };

        return [$x0, $y0, $x0 + self::ETIQUETTE_L, $y0 + self::ETIQUETTE_H];
    }

    /**
     * @param  array{float|int, float|int, float|int, float|int}  $a
     * @param  array{float|int, float|int, float|int, float|int}  $b
     */
    private static function seCouvrent(array $a, array $b): bool
    {
        return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
    }

    /** @param  array{float, float, float, float}  $boite */
    private static function dansLeDessin(array $boite): bool
    {
        return $boite[0] >= 0 && $boite[2] <= 100 && $boite[1] >= 0 && $boite[3] <= 100 && ! self::seCouvrent($boite, self::FAMILLE);
    }

    /** @return array{float, float} */
    private static function projeter(float $lon, float $lat): array
    {
        return [($lon - self::LON_OUEST) * self::ECHELLE, (self::LAT_NORD - $lat) * self::ECHELLE];
    }

    /** Math.round(n * 10) / 10 : la moitié s'arrondit vers le haut, comme en JavaScript, même pour un nombre négatif. */
    private static function arrondi(float $nombre): float
    {
        return floor($nombre * 10 + 0.5) / 10;
    }

    private static function arrondiEntier(float $nombre): int
    {
        return (int) floor($nombre + 0.5);
    }
}
