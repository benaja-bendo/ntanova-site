<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Un compte fermé n'ouvre plus aucune page privée, sur aucun appareil. Il peut seulement se rouvrir ou se déconnecter. */
final class ArreterCompteFerme
{
    private const PERMIS = ['compte.ferme', 'compte.rouvrir', 'logout', 'ecole.deconnexion', 'relais.deconnexion'];

    public function handle(Request $request, Closure $next): Response
    {
        $compte = $request->user();
        if (! $compte instanceof User || $compte->closed_at === null || $request->routeIs(self::PERMIS) || ! $this->prive($request)) {
            return $next($request);
        }
        abort_if($request->expectsJson() || $request->is('api/*'), 403);

        return redirect()->route('compte.ferme');
    }

    private function prive(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $garde) {
            if (is_string($garde) && ($garde === 'auth' || str_starts_with($garde, 'auth:') || $garde === 'password.confirm')) {
                return true;
            }
        }

        return ! $request->isMethodSafe();
    }
}
