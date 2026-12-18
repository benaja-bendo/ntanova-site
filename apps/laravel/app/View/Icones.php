<?php

declare(strict_types=1);

namespace App\View;

use InvalidArgumentException;

/** Les tracés des icônes du site, copiés de src/modele/carte/icones.ts (seulement celles des pages portées). */
final class Icones
{
    private const array TRACES = [
        'bas' => ['M6 9l6 6 6-6'],
        'bouclier' => ['M12 3l7 3v5c0 5-3 8.5-7 10-4-1.5-7-5-7-10V6z', 'M9 12l2.2 2.2L15.5 10'],
        'boussole' => ['M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0', 'M15.5 8.5l-2 5-5 2 2-5z'],
        'bulle' => ['M4 19.5l1.4-4.2A7.5 7.5 0 1 1 8.7 18.6z'],
        'cible' => ['M12 2v3M12 19v3M2 12h3M19 12h3', 'M5.5 12a6.5 6.5 0 1 0 13 0a6.5 6.5 0 1 0-13 0', 'M10.5 12a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0'],
        'coche' => ['M5 12.5l4.5 4.5L19 7.5'],
        'croix' => ['M6 6l12 12M18 6L6 18'],
        'document' => ['M6 3.5h8l4 4V20.5H6z', 'M14 3.5v4h4', 'M9 13h6M9 16.5h4'],
        'globe' => ['M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0', 'M3.5 9h17M3.5 15h17', 'M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z'],
        'loupe' => ['M4 10.5a6.5 6.5 0 1 0 13 0a6.5 6.5 0 1 0-13 0', 'M15.5 15.5L20 20'],
        'menu' => ['M4 7h16', 'M4 12h16', 'M4 17h16'],
        'oeil' => ['M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z', 'M9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0'],
        'suite' => ['M9 6l6 6-6 6'],
    ];

    /** @return list<string> */
    public static function traces(string $nom): array
    {
        return self::TRACES[$nom] ?? throw new InvalidArgumentException("Icône inconnue : {$nom}");
    }
}
