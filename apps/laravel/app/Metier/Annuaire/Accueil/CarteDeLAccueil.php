<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Le dessin de l'accueil : la trame du pays, les points jaunes et les étiquettes des villes (CarteDeLAccueil). */
final readonly class CarteDeLAccueil
{
    /**
     * @param  array{float, float, float, float}  $boite  La boîte du dessin (`viewBox`), marge comprise.
     * @param  string  $contour  Le contour du pays, en points SVG.
     * @param  list<PointJaune>  $points
     * @param  list<VilleDuDessin>  $villes
     */
    public function __construct(
        public array $boite,
        public string $contour,
        public float $pas,
        public float $rayon,
        public array $points,
        public array $villes,
    ) {}

    /** Un nombre écrit comme JavaScript l'écrit (String(n)) : `-36`, `9.3`, `527.3000000000001`. */
    public static function nombre(float $nombre): string
    {
        if ($nombre == floor($nombre) && abs($nombre) < 1e15) {
            return (string) (int) $nombre;
        }

        return (string) json_encode($nombre);
    }
}
