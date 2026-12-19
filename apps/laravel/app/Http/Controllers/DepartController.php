<?php

namespace App\Http\Controllers;

use App\Actions\Mandats\QuitterEcole;
use App\Models\Institution;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DepartController extends Controller
{
    public function index(Request $request): View
    {
        $compte = $request->user();
        $ecoles = Institution::query()->where(fn ($q) => $q->whereHas('memberships', fn ($m) => $m->where('user_id', $compte->id))
            ->orWhereHas('titres', fn ($t) => $t->where('user_id', $compte->id)->whereNull('revoked_at')))
            ->with(['memberships' => fn ($m) => $m->where('user_id', $compte->id)->with(['campus', 'fonction'])->latest(),
                'titres' => fn ($t) => $t->where('user_id', $compte->id)->whereNull('revoked_at')])->orderBy('name')->orderBy('id')->paginate(15);

        return view('acces', compact('ecoles'));
    }

    public function consequences(Request $request, string $ecole, QuitterEcole $action): View
    {
        $choix = $request->validate(['mandat' => 'nullable|uuid']);

        return view('depart', $action->handle($request->user(), $ecole, $choix['mandat'] ?? null));
    }

    public function quitter(Request $request, string $ecole, QuitterEcole $action): RedirectResponse
    {
        $choix = $request->validate(['mandat' => 'nullable|uuid', 'confirmation' => 'accepted', 'preuve' => 'required|string|size:64']);
        $action->handle($request->user(), $ecole, $choix['mandat'] ?? null, $choix['preuve']);

        return redirect()->route('acces.index')->with('status','Accès restitués. Votre compte personnel reste ouvert.');
    }
}
