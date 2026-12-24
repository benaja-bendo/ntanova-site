<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\ReponsesDesEcoles;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableauController extends Controller
{
    public function __invoke(Request $request, DemandesATraiter $demandes, ReponsesDesEcoles $reponses): View
    {
        $champs = $request->validate(['filtre' => ['nullable', Rule::in(array_keys(DemandesATraiter::FILTRES))], 'page' => 'nullable|integer|min:1']);
        $acteur = $request->user();
        $filtre = $champs['filtre'] ?? null;
        $gestes = $acteur->gestesInternes();

        return view('admin', $demandes->lire($acteur, $filtre, (int) ($champs['page'] ?? 1)) + [
            'filtre' => $filtre,
            'catalogue' => in_array('decider', $gestes, true),
            'ecoles' => array_intersect(['relire', 'publier'], $gestes) !== [] ? $reponses->lire() : null,
        ]);
    }
}
