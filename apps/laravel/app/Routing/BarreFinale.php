<?php

declare(strict_types=1);

namespace App\Routing;

use Illuminate\Support\Str;

/**
 * Les adresses de page de NTanova finissent par « / » (https://ntanova.com/ecoles/), comme celles que Google a indexées.
 * Un fichier (sitemap.xml, une image) et l'API n'en ont pas. Une seule règle, pour les liens produits et pour les renvois.
 */
final class BarreFinale
{
    /** Chemins sans barre finale, au format de Request::is(). */
    private const array SANS_BARRE = ['api', 'api/*', 'up'];

    public static function convient(string $chemin): bool
    {
        $chemin = trim($chemin, '/');

        if ($chemin === '') {
            return true;
        }

        return ! Str::is(self::SANS_BARRE, $chemin)
            && ! str_contains(Str::afterLast($chemin, '/'), '.');
    }
}
