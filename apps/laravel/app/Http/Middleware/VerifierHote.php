<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifierHote
{
    /** La liste vaut aussi pour les routes techniques et les erreurs, avant toute ouverture de session. */
    public function handle(Request $request, Closure $next): Response
    {
        $hotes = config('espaces.hotes');
        if ($hotes === []) {
            return $next($request);
        }

        $site = parse_url(config('app.url'));
        if (! in_array($request->getHost(), $hotes, true)
            || $request->getScheme() !== $site['scheme']
            || $request->getPort() !== ($site['port'] ?? ($request->isSecure() ? 443 : 80))) {
            return response('Adresse inconnue.', 421);
        }

        if ($request->is('_boost/*', 'storage/*')) {
            abort(404);
        }

        if (! $request->isMethodSafe() && $request->headers->has('origin')
            && $request->header('origin') !== $request->getSchemeAndHttpHost()) {
            abort(403);
        }

        return $next($request);
    }
}
