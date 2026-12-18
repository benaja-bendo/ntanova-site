<?php

declare(strict_types=1);

namespace App\Infrastructure\Fictif;

use App\Metier\Annuaire\CataloguePublic;
use App\Metier\Annuaire\FichePublique;
use App\Metier\Annuaire\Horaire;
use App\Metier\Annuaire\Niveau;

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
                niveaux: [Niveau::Maternelle, Niveau::Primaire, Niveau::College, Niveau::Lycee],
                horaires: [Horaire::Matin],
            ),
            new FichePublique(
                numero: '904316',
                slug: 'groupe-scolaire-exemple',
                nom: '[Groupe scolaire Exemple]',
                etiquette: 'Campus de Mongo-Mpoukou',
                ville: 'Pointe-Noire',
                arrondissement: 'Mongo-Mpoukou',
                niveaux: [Niveau::Maternelle, Niveau::Primaire],
                horaires: [],
            ),
        ];
    }
}
