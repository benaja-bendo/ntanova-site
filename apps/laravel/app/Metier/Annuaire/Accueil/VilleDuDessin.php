<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** L'étiquette d'une ville sur le dessin : au centre de ses écoles situées, posée où elle ne couvre rien. */
final readonly class VilleDuDessin
{
    /**
     * @param  float  $x  Le centre de ses écoles situées, en unités du dessin.
     * @param  float  $gauche  Le même point en pourcentage du dessin, pour poser l'étiquette HTML au-dessus.
     * @param  string  $place  `droite-milieu`, `gauche-haut`… (PlaceEtiquette).
     */
    public function __construct(
        public string $nom,
        public string $slug,
        public int $total,
        public float $x,
        public float $y,
        public float $gauche,
        public float $haut,
        public string $place,
    ) {}

    public function compte(): string
    {
        return Compte::ecoles($this->total);
    }
}
