<?php

namespace App\Http\Middleware;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Enums\RoleEcole;
use App\Models\SchoolMembership;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ChoisirMandat
{
    public function __construct(private ResoudreMandatSite $resolution) {}

    public function handle(Request $request, Closure $next): Response
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [, $mandat] = $this->resolution->pourDirection(
                $request->user(),
                $numero,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
                false,
            );
            $request->attributes->set('mandat', $mandat);

            return $next($request);
        }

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
