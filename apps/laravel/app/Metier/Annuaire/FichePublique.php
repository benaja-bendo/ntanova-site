<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Ce que les familles peuvent lire d'un campus publié. Son adresse est l'affaire des routes, pas du métier. */
final readonly class FichePublique
{
    /**
     * @param  string  $villeSlug  Le nom de la page de sa ville (`pointe-noire`).
     * @param  string  $arrondissementSlug  Celui de son arrondissement (`loandjili`).
     * @param  list<Niveau>  $niveaux
     * @param  list<Horaire>  $horaires
     * @param  ?float  $latitude  Sa position publiée ; rien quand elle n'est pas connue.
     * @param  list<Rythme>  $rythmes  Les rythmes de ses formations publiées, tous confondus.
     */
    public function __construct(
        public string $numero,
        public string $slug,
        public string $nom,
        public string $etiquette,
        public string $ville,
        public string $villeSlug,
        public string $arrondissement,
        public string $arrondissementSlug,
        public array $niveaux,
        public array $horaires,
        public ?float $latitude,
        public ?float $longitude,
        public array $rythmes,
    ) {}
}
