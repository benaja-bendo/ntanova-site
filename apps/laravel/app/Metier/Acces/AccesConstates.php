<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Ce que la base dit des accès de la personne, relu avec son propre jeton : un constat, pas une décision. Les droits
 * de chaque geste restent vérifiés par les fonctions de la base au moment du geste (lots 09 et 11).
 */
final readonly class AccesConstates
{
    /** @param  list<MandatConstate>  $mandats */
    public function __construct(
        public bool $administrateur,
        /** Administratrice et au niveau exigé (second facteur si la base l'exige) : `est_admin()`. */
        public bool $administrationOuverte,
        public bool $secondFacteurExigePourLAdministration,
        public bool $relaisActif,
        public array $mandats,
    ) {}
}
