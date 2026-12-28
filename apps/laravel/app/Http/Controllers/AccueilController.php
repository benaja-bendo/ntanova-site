<?php

namespace App\Http\Controllers;

use App\Actions\Recherche\LieuxPublics;
use App\Actions\Recherche\Suggerer;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function suggestions(Request $request, Suggerer $suggestions): JsonResponse
    {
        $champ = $request->query('champ');
        $terme = $request->query('terme') ?? '';
        abort_unless(in_array($champ, ['q', 'ou'], true) && is_string($terme) && mb_strlen($terme) <= 120, 400);

        return response()->json($suggestions->pour($champ, $terme), 200, ['X-Robots-Tag' => 'noindex']);
    }
}
