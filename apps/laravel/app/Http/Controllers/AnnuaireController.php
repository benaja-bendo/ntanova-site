<?php

namespace App\Http\Controllers;

use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\Criteres;
use App\Enums\MesureTrafic;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class AnnuaireController extends Controller
{
    public function index(Request $request, ChercherSites $recherche): View
    {
        $criteres = Criteres::depuis($request);
        $sites = $recherche->requete($criteres)->avecVignette()->paginate(12)->withPath(route('annuaire').'/')->appends($criteres->valeurs);
        abort_if($sites->currentPage() > $sites->lastPage(), 404);
        $filtres = $recherche->filtres();
        $autres = collect();
        if ($sites->onFirstPage() && $criteres->texte->langues() && ! in_array('bilingue', $criteres->texte->mots, true)) {
            $autres = $recherche->requete($criteres, true)->avecVignette()->whereNotIn('campuses.id', $sites->getCollection()->modelKeys())->limit(4)->get();
        }
        $propositions = $sites->total() ? [] : $recherche->propositions($criteres);
        $indexable = ! Arr::except($criteres->valeurs, ['page']);
        $page = $sites->currentPage();
        $canonique = AdressesPubliques::absolue('ecoles/'.($indexable && $page > 1 ? '?page='.$page : ''));
        $titre = 'Écoles et formations au Congo-Brazzaville'.($page > 1 ? ' · Page '.$page : '');
        $description = 'Trouvez les établissements par ville, quartier, formation ou niveau. Consultez leurs cours, les frais publiés et les repères avant de vous déplacer.';
        $mesure = $criteres->carte()
            ? MesureTrafic::VisiteCarte
            : (Arr::except($criteres->valeurs, ['page']) !== [] ? MesureTrafic::Recherche : MesureTrafic::VisiteAnnuaire);
        $request->attributes->set('mesure_trafic', [$mesure, null]);

        return view('annuaire', compact('sites', 'filtres', 'autres', 'propositions', 'criteres', 'canonique', 'indexable', 'titre', 'description'));
    }
}
