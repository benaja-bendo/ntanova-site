<?php

namespace App\Enums;

/** Ce que vaut une page aujourd'hui, du plus bas au plus haut. Une page n'en porte qu'un : le plus haut atteint. */
enum NiveauPage: string
{
    case Ajoutee = 'ajoutee';
    case Declaree = 'declaree';
    case Vue = 'vue';
    case Verifiee = 'verifiee';
    case Tenue = 'tenue';

    /** Une déclaration ne vaut pas plus qu'un ajout : personne n'est encore allé voir. */
    public function rang(): int
    {
        return match ($this) {
            self::Ajoutee, self::Declaree => 1,
            self::Vue => 2,
            self::Verifiee => 3,
            self::Tenue => 4,
        };
    }

    public function libelle(): string
    {
        return match ($this) {
            self::Ajoutee => 'Ajoutée par NTanova',
            self::Declaree => 'Déclarée par l’école',
            self::Vue => 'Vue sur place',
            self::Verifiee => 'Vérifiée avec l’école',
            self::Tenue => 'Tenue par l’école',
        };
    }

    public function icone(): string
    {
        return match ($this) {
            self::Ajoutee => 'recherche',
            self::Declaree => 'compte',
            self::Vue => 'oeil',
            self::Verifiee => 'coche',
            self::Tenue => 'ecole',
        };
    }

    /** Ce que la pastille veut dire, pour une famille. */
    public function explication(): string
    {
        return match ($this) {
            self::Ajoutee => 'NTanova a préparé la page à distance. Vérifiez l’adresse avant de partir.',
            self::Declaree => 'L’école a transmis ses informations à NTanova. Elle n’a pas encore confirmé la page.',
            self::Vue => 'Un relais est passé devant l’école à la date indiquée. Les places restent à vérifier.',
            self::Verifiee => 'L’école a confirmé le contenu de cette page. Elle peut le faire sans compte.',
            self::Tenue => 'La direction a confirmé cette page et peut la mettre à jour depuis son compte.',
        };
    }
}
