<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Auth\PersonneConnectee;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Une page qui demande le second facteur (l'administration, lot 11) : après `auth`. Une session au mot de passe seul
 * passe par le code ; un compte sans facteur reçoit un refus, l'activation restant dans l'espace actuel.
 * La base vérifie de son côté le niveau du jeton (`est_admin()`) : cette page ne fait que l'anticiper.
 */
final class ExigerDeuxFacteurs
{
    public function handle(Request $request, Closure $next): Response
    {
        $personne = $request->user();
        if (! $personne instanceof PersonneConnectee) {
            throw new AuthenticationException;
        }
        $identite = $personne->identite;
        if ($identite->aPasseLeSecondFacteur()) {
            return $next($request);
        }
        if ($identite->aUnSecondFacteur()) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('connexion.code');
        }

        abort(403, 'Cette page demande un second facteur. Activez-le d’abord depuis votre espace.');
    }
}
