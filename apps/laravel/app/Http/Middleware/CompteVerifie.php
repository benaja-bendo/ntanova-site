<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Metier\Acces\Identite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CompteVerifie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('ntanova.comptes.pilote') === 'laravel') {
            $personne = app(Identite::class);
            abort_if($personne->minimumAppareils === 2 && count($personne->secondsFacteurs) < 2, 403);
            if ($personne->aUnSecondFacteur() && ! $personne->aPasseLeSecondFacteur()) {
                if ($request->isMethod('GET')) {
                    $request->session()->put('url.intended', $request->url());
                }

                return redirect()->route('connexion.code');
            }
        }

        return $next($request);
    }
}
