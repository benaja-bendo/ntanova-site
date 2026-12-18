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

    public static function depuisLaBase(mixed $admin, mixed $relais, mixed $mandats): self
    {
        $admin = is_array($admin) ? $admin : [];

        return new self(
            administrateur: ($admin['administrateur'] ?? false) === true,
            administrationOuverte: ($admin['acces'] ?? false) === true,
            secondFacteurExigePourLAdministration: ($admin['aal2_exige'] ?? true) === true,
            relaisActif: $relais === true,
            mandats: array_values(array_map(
                fn (array $m) => new MandatConstate(
                    ecole: is_string($m['institution_name'] ?? null) ? $m['institution_name'] : '',
                    site: is_string($m['campus_name'] ?? null) ? $m['campus_name'] : null,
                    role: is_string($m['role'] ?? null) ? $m['role'] : '',
                    statut: is_string($m['status'] ?? null) ? $m['status'] : '',
                    numeroPublic: ($m['can_authorize_public_phone'] ?? false) === true,
                ),
                array_filter(is_array($mandats) ? $mandats : [], is_array(...)),
            )),
        );
    }
}
