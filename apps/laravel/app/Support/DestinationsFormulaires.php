<?php

namespace App\Support;

/**
 * Où un formulaire peut mener, redirections comprises : Chrome bloque tout autre trajet.
 * Google n'y figure pas : on y va par un lien, jamais par un formulaire.
 */
final class DestinationsFormulaires
{
    /** Se connecter et se déconnecter passent d'une adresse à l'autre ; aucun autre trajet n'en a besoin. */
    private const TRAJETS = ['site' => ['ecole', 'relais'], 'ecole' => ['site', 'relais'], 'relais' => ['site']];

    public static function pour(string $hote): string
    {
        $hotes = config('espaces.hotes');
        $site = parse_url((string) config('app.url'));
        $origines = ["'self'"];
        foreach (self::TRAJETS[array_search($hote, $hotes, true)] ?? [] as $espace) {
            $origines[] = $site['scheme'].'://'.$hotes[$espace].(isset($site['port']) ? ':'.$site['port'] : '');
        }

        return implode(' ', $origines);
    }
}
