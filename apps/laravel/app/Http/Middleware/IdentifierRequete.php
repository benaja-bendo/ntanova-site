<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** Un identifiant par requête, dans chaque ligne de journal et dans l'en-tête X-Request-Id de la réponse. */
final class IdentifierRequete
{
    public function handle(Request $request, Closure $next): Response
    {
        $identifiant = (string) Str::uuid();
        Context::add('requete', $identifiant);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $identifiant);

        return $response;
    }
}
