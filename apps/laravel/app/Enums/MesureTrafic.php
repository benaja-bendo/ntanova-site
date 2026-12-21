<?php

namespace App\Enums;

enum MesureTrafic: string
{
    case VisiteAccueil = 'visite_accueil';
    case VisiteAnnuaire = 'visite_annuaire';
    case Recherche = 'recherche';
    case VisiteCarte = 'visite_carte';
    case VisiteFiche = 'visite_fiche';
    case VisiteLieu = 'visite_lieu';
    case VisiteOrienter = 'visite_orienter';
    case VisitePourEcoles = 'visite_pour_ecoles';
    case VisiteEditoriale = 'visite_editoriale';
    case PartageFiche = 'partage_fiche';
    case ClicContact = 'clic_contact';

    public function libelle(): string
    {
        return match ($this) {
            self::VisiteAccueil => 'Accueil',
            self::VisiteAnnuaire => 'Annuaire (liste)',
            self::Recherche => 'Recherches et filtres',
            self::VisiteCarte => 'Vue carte',
            self::VisiteFiche => 'Pages d’école',
            self::VisiteLieu => 'Villes et quartiers',
            self::VisiteOrienter => 'S’orienter',
            self::VisitePourEcoles => 'Pour les écoles',
            self::VisiteEditoriale => 'Pages d’information',
            self::PartageFiche => 'Partages de page',
            self::ClicContact => 'Clics contact école',
        };
    }

    public function estVisite(): bool
    {
        return ! in_array($this, [self::PartageFiche, self::ClicContact], true);
    }

    public function exigeSite(): bool
    {
        return in_array($this, [self::VisiteFiche, self::PartageFiche, self::ClicContact], true);
    }

    /** @return list<string> */
    public static function valeurs(): array
    {
        return array_map(static fn (self $cas): string => $cas->value, self::cases());
    }
}
