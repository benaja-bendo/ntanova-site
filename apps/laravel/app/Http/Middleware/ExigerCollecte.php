<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ExigerCollecte
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->estRelais()) {
            return response()->json(['code' => 'acces_inactif', 'message' => 'Votre accès relais n’est plus actif. Les envois sont arrêtés.'], 403);
        }
        if (! $request->isMethodSafe() && $request->header('X-Relais-Auteur') !== $request->user()->id) {
            return response()->json(['code' => 'auteur', 'message' => 'Reconnectez le compte qui a créé la fiche.'], 401);
        }

        return $next($request);
    }
}
