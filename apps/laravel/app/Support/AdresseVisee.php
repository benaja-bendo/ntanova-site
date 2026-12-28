<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDemandee;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** La page demandée avant la connexion, relue par les routes : l’adresse gardée en session n’est jamais affichée telle quelle. */
final class AdresseVisee
{
    /** @return ?array{route:RouteDemandee,choix:array<string,mixed>} */
    public static function lire(Request $request, string $nom): ?array
    {
        $adresse = $request->session()->get('url.intended');
        if (! is_string($adresse)) {
            return null;
        }
        $demande = Request::create($adresse);
        try {
            $route = Route::getRoutes()->match($demande);
        } catch (HttpException) {
            return null;
        }

        return $route->getName() === $nom ? ['route' => $route, 'choix' => $demande->query()] : null;
    }
}
