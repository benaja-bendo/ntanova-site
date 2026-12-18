<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Routing\BarreFinale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** /ecoles renvoie définitivement (301) vers /ecoles/ : une seule adresse par page pour les moteurs de recherche. */
final class AjouterBarreFinale
{
    public function handle(Request $request, Closure $next): Response
    {
        // Un seul « / » en tête : « //exemple.com » ne doit jamais devenir un renvoi vers un autre domaine.
        $chemin = '/'.ltrim($request->getPathInfo(), '/');
        $lecture = $request->isMethod('GET') || $request->isMethod('HEAD');

        if (! $lecture || str_ends_with($chemin, '/') || ! BarreFinale::convient($chemin)) {
            return $next($request);
        }

        // Les paramètres suivent tels quels, dans leur ordre (getQueryString() les trierait).
        $adresse = $request->getRequestUri();
        $requete = str_contains($adresse, '?') ? '?'.Str::after($adresse, '?') : '';

        return redirect()->to($chemin.$requete, 301);
    }
}
