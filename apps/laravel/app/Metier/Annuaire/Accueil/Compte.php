<?php

declare(strict_types=1);

namespace App\Metier\Annuaire\Accueil;

/** Les nombres d'écoles, écrits comme le site Astro (compterEcoles, voirLesEcoles). */
final class Compte
{
    public static function ecoles(int $nombre): string
    {
        return $nombre === 1 ? '1 école' : self::nombre($nombre).' écoles';
    }

    /** Le lien du repère « Trouver une école » : le nombre de l'annuaire, jamais « toutes les écoles ». */
    public static function voirLesEcoles(int $total): string
    {
        return match (true) {
            $total <= 0 => 'Voir la liste',
            $total === 1 => 'Voir l’école',
            default => 'Voir les '.self::nombre($total).' écoles',
        };
    }

    /** « 1 234 » avec l'espace fine insécable de toLocaleString('fr-FR'). */
    private static function nombre(int $nombre): string
    {
        return number_format($nombre, 0, ',', "\u{202F}");
    }
}
