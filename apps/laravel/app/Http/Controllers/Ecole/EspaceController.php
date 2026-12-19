<?php

namespace App\Http\Controllers\Ecole;

use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class EspaceController extends Controller
{
    public function choisir(Request $request, string $ecole): View
    {
        $mandats = SchoolMembership::query()->disponibles($request->user())->where('institution_id', $ecole)
            ->with(['campus', 'institution', 'fonction'])->orderBy('role')->orderBy('id')->get();
        $titres = SchoolOwnership::query()->enExercice()->where('user_id', $request->user()->id)->where('institution_id', $ecole)->with(['campus', 'institution'])->get();
        abort_if($mandats->isEmpty() && $titres->isEmpty(), 404);

        return view('ecole.choisir', ['mandats' => $mandats, 'titres' => $titres, 'ecole' => $mandats->isNotEmpty() ? $mandats->first()->institution : $titres->first()->institution]);
    }

    public function espace(Request $request, string $mandat): View
    {
        $compte = $request->user();
        $actif = SchoolMembership::query()->disponibles($compte)->with(['campus', 'institution', 'fonction'])->findOrFail($mandat);

        return view('ecole.espace', [
            'mandat' => $actif,
            'accords' => collect(RubriquePublique::cases())->map(fn ($section) => ['rubrique' => $section, 'sites' => Campus::query()->visiblesPar($compte, $actif, $section->permission())->orderBy('label')->get()]),
            'sites' => Campus::query()->visiblesPar($compte, $actif)->orderBy('label')->orderBy('id')->get(),
        ]);
    }
}
