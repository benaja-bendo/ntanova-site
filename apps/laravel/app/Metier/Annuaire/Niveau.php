<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Les niveaux d'enseignement, dans l'ordre de src/modele/listes.ts (niveau) et avec les libellés de src/modele/libelles.ts. */
enum Niveau: string
{
    case Creche = 'creche';
    case Maternelle = 'maternelle';
    case Primaire = 'primaire';
    case College = 'college';
    case Lycee = 'lycee';
    case Technique = 'technique';
    case Superieur = 'superieur';
    case AutreFormation = 'autre_formation';

    public function libelle(): string
    {
        return match ($this) {
            self::Creche => 'Crèche ou garderie',
            self::Maternelle => 'Maternelle',
            self::Primaire => 'Primaire',
            self::College => 'Collège',
            self::Lycee => 'Lycée',
            self::Technique => 'Technique ou professionnel',
            self::Superieur => 'Supérieur',
            self::AutreFormation => 'Autre formation',
        };
    }
}
