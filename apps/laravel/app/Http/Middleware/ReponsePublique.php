<?php

namespace App\Http\Middleware;

use App\Support\AdressesPubliques;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReponsePublique
{
    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);
        $entetes = $reponse->headers;
        $entetes->set('Referrer-Policy', 'no-referrer');
        $entetes->set('X-Content-Type-Options', 'nosniff');
        $entetes->set('Cache-Control', 'private, no-store');
        $entetes->set('Permissions-Policy', 'microphone=(), camera=(), geolocation=(self)');
        $entetes->set('Content-Security-Policy', "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:");
        if (! AdressesPubliques::indexable()) {
            $entetes->set('X-Robots-Tag', 'noindex');
        }

        return $reponse;
    }
}
