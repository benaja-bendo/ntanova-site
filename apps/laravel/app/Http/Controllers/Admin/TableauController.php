<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pilotage\IndicateursAdmin;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class TableauController extends Controller
{
    public function __invoke(Request $request, IndicateursAdmin $indicateurs): View
    {
        $utilisateur = $request->user();

        return view('admin', [
            'relecture' => $utilisateur->peutEnInterne('relire'),
            'acces' => $utilisateur->peutEnInterne('acces'),
            'publication' => $utilisateur->peutEnInterne('publier'),
            'decision' => $utilisateur->peutEnInterne('decider'),
            'assistance' => $utilisateur->peutEnInterne('assister'),
            'pilotage' => $indicateurs->calculer($utilisateur),
        ]);
    }
}
