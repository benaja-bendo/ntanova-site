<?php

declare(strict_types=1);

namespace App\Routing;

use Illuminate\Routing\Route;
use Illuminate\Support\Str;

/**
 * Les pages publiques de NTanova finissent par « / » (https://ntanova.com/ecoles/), comme celles que Google a indexées.
 * Un fichier (sitemap.xml, une image), l'API et les routes avec session n'en ont pas : ces dernières gardent l'adresse
 * de Laravel, que ses liens signés (vérification d'adresse, invitation) relisent sans barre. Une seule règle, pour les
 * liens produits et pour les renvois.
 */
final class BarreFinale
{
    /** Le groupe des pages publiques (bootstrap/app.php), où AjouterBarreFinale renvoie l'adresse sans barre. */
    public const string GROUPE = 'public';

    /** Chemins sans barre finale, au format de Request::is(). */
    private const array SANS_BARRE = ['api', 'api/*', 'up'];

    /** Une adresse écrite (url('/pour-les-ecoles')) : la barre, sauf pour un fichier, l'API et la santé. */
    public static function convient(string $chemin): bool
    {
        $chemin = trim($chemin, '/');

        if ($chemin === '') {
            return true;
        }

        return ! Str::is(self::SANS_BARRE, $chemin)
            && ! str_contains(Str::afterLast($chemin, '/'), '.');
    }

    /** L'adresse d'une route : la barre seulement pour une page du groupe public. */
    public static function pourLaRoute(Route $route, string $chemin): bool
    {
        return in_array(self::GROUPE, $route->middleware(), true) && self::convient($chemin);
    }
}
