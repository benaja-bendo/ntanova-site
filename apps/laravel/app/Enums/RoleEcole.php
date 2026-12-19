<?php

namespace App\Enums;

/**
 * Rôle d'école : un droit sur un établissement ou un site, jamais un rôle Spatie.
 */
enum RoleEcole: string
{
    case ResponsableDePage = 'responsable_de_page';
    case Personnel = 'personnel';
    case Directeur = 'directeur';
    case GestionnaireDePage = 'gestionnaire_de_page';

    public function libelle(): string
    {
        return match ($this) {
            self::ResponsableDePage => 'Responsable de page',
            self::Personnel => 'Personnel',
            self::Directeur => 'Directeur',
            self::GestionnaireDePage => 'Gestionnaire de page',
        };
    }
}
