<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Ce que les familles peuvent lire d'un campus publié. Son adresse est l'affaire des routes, pas du métier. */
final readonly class FichePublique
{
    /**
     * @param  list<Niveau>  $niveaux
     * @param  list<Horaire>  $horaires
     */
    public function __construct(
        public string $numero,
        public string $slug,
        public string $nom,
        public string $etiquette,
        public string $ville,
        public string $arrondissement,
        public array $niveaux,
        public array $horaires,
    ) {}
}
