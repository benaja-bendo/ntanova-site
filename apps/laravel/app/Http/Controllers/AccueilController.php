<?php

namespace App\Http\Controllers;

use App\Actions\Editorial\Orienter;
use App\Actions\Recherche\CompterParVille;
use App\Actions\Recherche\LieuxPublics;
use App\Actions\Recherche\Suggerer;
use App\Actions\Recherche\TexteRecherche;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AccueilController extends Controller
{
    public function __invoke(LieuxPublics $localites): View
    {
        $lieux = $localites->tous();
        $villes = $localites->villes($lieux);
        // La clé sous laquelle « /villes.json » compte chaque ville pendant la saisie, pour la liste et le dessin.
        $villes = array_map(fn ($ville) => $ville + ['cle' => TexteRecherche::normaliser($ville['nom'])], $villes);
        $points = $localites->reperes($villes);
        $suggestions = array_unique(array_column(array_filter($lieux, fn ($lieu) => $lieu['total'] > 0), 'nom'));
        $donnees = ['@context' => 'https://schema.org', '@type' => 'WebSite', 'url' => AdressesPubliques::absolue('/'), 'name' => 'NTanova', 'inLanguage' => 'fr-CG'];

        return view('accueil', compact('villes', 'points', 'suggestions', 'donnees') + ['idees' => Orienter::idees()]);
    }

    /** Les nombres de « Explorer par ville » et du dessin, pour les mots en cours de saisie. */
    public function villes(Request $request, CompterParVille $compte): JsonResponse
    {
        $mots = $request->query('q') ?? '';
        abort_unless(is_string($mots) && mb_strlen($mots) <= 100, 400);

        return response()->json(['villes' => (object) $compte->pour(Str::squish($mots))], 200, ['X-Robots-Tag' => 'noindex']);
    }

    public function suggestions(Request $request, Suggerer $suggestions): JsonResponse
    {
        $champ = $request->query('champ');
        $terme = $request->query('terme') ?? '';
        abort_unless(in_array($champ, ['q', 'ou'], true) && is_string($terme) && mb_strlen($terme) <= 120, 400);

        return response()->json($suggestions->pour($champ, $terme), 200, ['X-Robots-Tag' => 'noindex']);
    }
}
