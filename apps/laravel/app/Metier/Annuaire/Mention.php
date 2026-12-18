<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Les mentions datées d'une fiche (Provenance et src/modele/mentions.ts) : aucune ne se dit plus forte qu'une autre. */
enum Mention: string
{
    case Relevee = 'relevee';
    case Declaree = 'declaree';
    case Ajoutee = 'ajoutee';
    case Verifiee = 'verifiee';

    public function libelle(): string
    {
        return match ($this) {
            self::Relevee => 'Vue sur place',
            self::Declaree => 'Déclarée par l’école',
            self::Ajoutee => 'Ajoutée par NTanova',
            self::Verifiee => 'Confirmée par la direction',
        };
    }

    /** Le genre visuel, celui des classes `.mention-datee-…`. */
    public function genre(): string
    {
        return match ($this) {
            self::Relevee => 'terrain',
            self::Declaree => 'ecole',
            self::Ajoutee => 'ajoutee',
            self::Verifiee => 'direction',
        };
    }

    /** L'icône : l'œil du passage, le document de l'école, le bouclier de l'accord ; rien pour une fiche ajoutée. */
    public function icone(): ?string
    {
        return match ($this) {
            self::Relevee => 'oeil',
            self::Declaree => 'document',
            self::Ajoutee => null,
            self::Verifiee => 'bouclier',
        };
    }

    /** Ce que dit la mention, en une phrase, partout où elle s'explique. */
    public function sens(): string
    {
        return match ($this) {
            self::Relevee => 'Un relais est passé devant l’école ce jour-là et a photographié son enseigne.',
            self::Declaree => 'La direction a transmis ses informations, que l’équipe a saisies.',
            self::Ajoutee => 'L’équipe a ajouté la fiche. Personne n’est encore passé, l’école ne l’a pas déclarée.',
            self::Verifiee => 'La direction a relu la fiche et donné son accord, à une date. Cette mention ne s’achète pas.',
        };
    }
}
