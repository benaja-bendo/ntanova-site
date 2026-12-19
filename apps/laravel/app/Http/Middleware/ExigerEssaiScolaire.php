<?php

namespace App\Http\Middleware;

use App\Support\ServicesScolaires;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ExigerEssaiScolaire
{
    public function handle(Request $request, Closure $next, string $service = 'etudiant'): Response
    {
        ServicesScolaires::exiger($service);

        return $next($request);
    }
}
