<?php

namespace App\Enums;

/**
 * Rôle d'école : un droit sur un établissement ou un site, jamais un rôle Spatie.
 */
enum RoleEcole: string
{
    case Directeur = 'directeur';
    case GestionnaireDePage = 'gestionnaire_de_page';

    public function libelle(): string
    {
        return match ($this) {
            self::Directeur => 'Directeur',
            self::GestionnaireDePage => 'Gestionnaire de page',
        };
    }
}
