<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Identite\SuiviDesDemarches;
use App\Models\TeachingAssignment;
use App\Support\ServicesScolaires;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Les pages du menu « Mon compte » qui mènent à toutes les autres. */
class NavigationCompteController extends Controller
{
    public function demandes(Request $request, SuiviDesDemarches $suivi): View
    {
        $compte = $request->user();

        return view('mon-compte.demandes', [
            'enseigne' => ServicesScolaires::actif('professeur') && TeachingAssignment::query()->where('user_id', $compte->id)->ouvertes()->exists(),
            'relais' => $compte->estRelais(),
            'demarches' => $suivi->pour($compte),
        ]);
    }

    public function espaces(Request $request, AccesEcoles $acces): View
    {
        $compte = $request->user();
        $fonctions = $acces->fonctions($compte);

        return view('mon-compte.espaces', [
            'fonctions' => $fonctions,
            'ecoles' => $acces->etablissements($fonctions, pagesPubliques: true),
            'fermees' => $acces->fermees($compte),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->estRelais(),
        ]);
    }

    public function plus(): View
    {
        return view('mon-compte.plus');
    }
}
