<?php

namespace App\Http\Controllers;

use App\Actions\Recherche\LieuxPublics;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;

final class AccueilController extends Controller
{
    public function __invoke(LieuxPublics $localites): View
    {
        $lieux = $localites->tous();
        $villes = $localites->villes($lieux);
        $points = $localites->reperes($villes);
        $suggestions = array_unique(array_column(array_filter($lieux, fn ($lieu) => $lieu['total'] > 0), 'nom'));
        $donnees = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'url' => AdressesPubliques::absolue('/'), 'name' => 'NTanova', 'inLanguage' => 'fr-CG'];

        return view('accueil', compact('villes', 'points', 'suggestions', 'donnees'));
    }
}
