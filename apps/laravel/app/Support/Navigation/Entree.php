<?php

namespace App\Support\Navigation;

/** Une ligne du menu. « large » : colonne de l'ordinateur seulement ; « etroit » : barre du téléphone seulement. */
final readonly class Entree
{
    public function __construct(
        public string $cle,
        public string $libelle,
        public string $url,
        public string $icone,
        public ?string $courant = null,
        public ?string $largeur = null,
        public int $nouveaux = 0,
    ) {}

    public function avec(?string $courant, ?string $largeur = null): self
    {
        return new self($this->cle, $this->libelle, $this->url, $this->icone, $courant, $largeur ?? $this->largeur, $this->nouveaux);
    }
}
