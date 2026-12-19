<?php

namespace App\Http\Controllers\Ecole;

use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class EspaceController extends Controller
{
    public function choisir(Request $request, string $ecole): View
    {
        $mandats = SchoolMembership::query()->disponibles($request->user())->where('institution_id', $ecole)
            ->with(['campus', 'institution'])->orderBy('role')->orderBy('id')->get();
        abort_if($mandats->isEmpty(), 404);

        return view('ecole.choisir', ['mandats' => $mandats, 'ecole' => $mandats->first()->institution]);
    }

    public function espace(Request $request, string $mandat): View
    {
        $compte = $request->user();
        $actif = SchoolMembership::query()->disponibles($compte)->with(['campus', 'institution'])->findOrFail($mandat);

        return view('ecole.espace', [
            'mandat' => $actif,
            'sites' => Campus::query()->visiblesPar($compte, $actif)->orderBy('label')->orderBy('id')->get(),
        ]);
    }
}
