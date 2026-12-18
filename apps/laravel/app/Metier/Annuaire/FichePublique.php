<?php

namespace App\Metier\Annuaire;

final readonly class FichePublique
{
    /**
     * @param  list<string>  $niveaux
     * @param  list<string>  $horaires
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

    public function chemin(): string
    {
        return "/ecoles/{$this->slug}-{$this->numero}/";
    }
}
