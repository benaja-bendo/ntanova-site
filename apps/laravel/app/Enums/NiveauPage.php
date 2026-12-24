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
            self::Ajoutee => 'NTanova a préparé cette page à distance, sans aller devant l’école. L’école ne l’a pas encore relue. Vérifiez l’adresse avant de vous déplacer.',
            self::Declaree => 'L’école nous a envoyé elle-même ses renseignements. Elle reste au niveau 1 tant que nous ne sommes pas allés la voir et qu’elle n’a pas relu sa page.',
            self::Vue => 'Une personne de NTanova est allée devant l’école, à la date écrite. Cela ne dit rien des cours ni des places.',
            self::Verifiee => 'L’école a relu sa page et nous a dit oui, au téléphone, sur WhatsApp, sur place ou par le formulaire.',
            self::Tenue => 'La direction a son compte. Elle a relu sa page et la met à jour elle-même.',
        };
    }
}
