<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

interface CataloguePublic
{
    public function parNumero(string $numero): ?FichePublique;

    /** @return list<FichePublique> */
    public function fiches(): array;
}
