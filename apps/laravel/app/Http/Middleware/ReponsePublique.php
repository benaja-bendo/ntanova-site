<?php

namespace App\Http\Middleware;

use App\Http\Controllers\CarteController;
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
        if (! $entetes->has('Cache-Control') || ! str_contains((string) $entetes->get('Cache-Control'), 'public')) {
            $entetes->set('Cache-Control', 'private, no-store');
        }
        $entetes->set('Permissions-Policy', 'microphone=(), camera=(), geolocation=(self)');
        $connectSrc = "'self'";
        $tuiles = CarteController::urlTuiles();
        if ($tuiles !== null && str_starts_with($tuiles, 'https://')) {
            $parties = parse_url($tuiles);
            if (is_array($parties) && isset($parties['scheme'], $parties['host'])) {
                $origine = $parties['scheme'].'://'.$parties['host'].(isset($parties['port']) ? ':'.$parties['port'] : '');
                $connectSrc .= ' '.$origine;
            }
        }
        $entetes->set('Content-Security-Policy', "default-src 'self'; connect-src {$connectSrc}; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:");
        if (! AdressesPubliques::indexable()) {
            $entetes->set('X-Robots-Tag', 'noindex');
        }

        return $reponse;
    }
}
