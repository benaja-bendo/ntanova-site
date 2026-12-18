<?php

declare(strict_types=1);

namespace App\Routing;

use Illuminate\Routing\Route;
use Illuminate\Routing\UrlGenerator;

/**
 * Le générateur d'adresses de Laravel retire toujours la barre finale. Celui-ci la remet sur les pages publiques,
 * pour que route(), url() et redirect() donnent directement l'adresse indexée, sans renvoi (voir BarreFinale).
 */
final class GenerateurAdresses extends UrlGenerator
{
    public function format($root, $path, $route = null)
    {
        $adresse = parent::format($root, $path, $route);

        $avecBarre = $route instanceof Route
            ? BarreFinale::pourLaRoute($route, $path)
            : BarreFinale::convient($path);

        return $avecBarre ? $adresse.'/' : $adresse;
    }
}
