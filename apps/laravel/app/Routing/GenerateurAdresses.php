<?php

declare(strict_types=1);

namespace App\Routing;

use Illuminate\Routing\UrlGenerator;

/**
 * Le générateur d'adresses de Laravel retire toujours la barre finale. Celui-ci la remet sur les adresses de page,
 * pour que route(), url() et redirect() donnent directement l'adresse indexée, sans renvoi.
 */
final class GenerateurAdresses extends UrlGenerator
{
    public function format($root, $path, $route = null)
    {
        $adresse = parent::format($root, $path, $route);

        return BarreFinale::convient($path) ? $adresse.'/' : $adresse;
    }
}
