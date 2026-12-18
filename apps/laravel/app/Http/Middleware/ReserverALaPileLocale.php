<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La branche de migration ne sert rien hors du poste de développement et des tests.
 * À retirer le jour où la mise en ligne de Laravel est décidée.
 */
final class ReserverALaPileLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app()->environment('local', 'testing'), 404);

        return $next($request);
    }
}
