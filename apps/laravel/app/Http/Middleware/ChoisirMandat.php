<?php

namespace App\Http\Middleware;

use App\Enums\RoleEcole;
use App\Models\SchoolMembership;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ChoisirMandat
{
    public function handle(Request $request, Closure $next): Response
    {
        $disponibles = SchoolMembership::query()->disponibles($request->user());
        if ($request->query->has('mandat')) {
            $id = $request->query('mandat');
            abort_unless(is_string($id) && Str::isUuid($id), 404);
            $mandat = $disponibles->findOrFail($id);
        } else {
            // Les anciens liens n'identifient un rôle que si le compte n'a qu'un mandat.
            $choix = $disponibles->limit(2)->get();
            abort_unless($choix->count() === 1, 403);
            $mandat = $choix->sole();
        }
        abort_unless($mandat->role === RoleEcole::Directeur, 403);
        $request->attributes->set('mandat', $mandat);

        return $next($request);
    }
}
