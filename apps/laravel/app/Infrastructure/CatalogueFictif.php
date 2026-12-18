<?php

namespace App\Infrastructure;

use App\Metier\Annuaire\CataloguePublic;
use App\Metier\Annuaire\FichePublique;

// Sous-ensemble de src/infra/faux/catalogue.ts. Le parcours compare les deux rendus.
final class CatalogueFictif implements CataloguePublic
{
    public function parNumero(string $numero): ?FichePublique
    {
        foreach ($this->fiches() as $fiche) {
            if ($fiche->numero === $numero) {
                return $fiche;
            }
        }

        return null;
    }

    public function fiches(): array
    {
        return [
            new FichePublique(
                numero: '158427',
                slug: 'groupe-scolaire-exemple',
                nom: '[Groupe scolaire Exemple]',
                etiquette: 'Campus du quartier',
                ville: 'Pointe-Noire',
                arrondissement: 'Loandjili',
                niveaux: ['maternelle', 'primaire', 'college', 'lycee'],
                horaires: ['matin'],
            ),
            new FichePublique(
                numero: '904316',
                slug: 'groupe-scolaire-exemple',
                nom: '[Groupe scolaire Exemple]',
                etiquette: 'Campus de Mongo-Mpoukou',
                ville: 'Pointe-Noire',
                arrondissement: 'Mongo-Mpoukou',
                niveaux: ['maternelle', 'primaire'],
                horaires: [],
            ),
        ];
    }
}
