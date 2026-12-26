<?php

namespace App\Http\Controllers;

use App\Actions\Pages\NiveauDePage;
use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\CorrigerRecherche;
use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\LieuxPublics;
use App\Actions\Trafic\MotsDeRecherche;
use App\Enums\MesureTrafic;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class AnnuaireController extends Controller
{
    public function index(Request $request, ChercherSites $recherche, CorrigerRecherche $correction, LieuxPublics $localites, NiveauDePage $calcul): View
    {
        $criteres = Criteres::depuis($request);
        $paginer = fn (Criteres $lus) => $recherche->requete($lus)->avecVignette()->paginate(12)->withPath(route('annuaire').'/')->appends($criteres->valeurs);
        $sites = $paginer($criteres);
        $relecture = $sites->total() ? null : $correction->relire($criteres);
        // L'adresse et le champ gardent les mots tapés ; les résultats suivent les mots retenus.
        $lus = $relecture->retenus ?? $criteres;
        if ($lus !== $criteres) {
            $sites = $paginer($lus);
        }
        abort_if($sites->currentPage() > $sites->lastPage(), 404);
        $filtres = $recherche->filtres();
        $autres = collect();
        if ($sites->onFirstPage() && $lus->texte->langues() && ! in_array('bilingue', $lus->texte->mots, true)) {
            $autres = $recherche->requete($lus, true)->avecVignette()->whereNotIn('campuses.id', $sites->getCollection()->modelKeys())->limit(4)->get();
        }
        $niveaux = $calcul->pour([...$sites->items(), ...$autres]);
        $possibles = $relecture->possibles ?? [];
        $pistes = $sites->total() ? [] : $recherche->pistes($criteres, $relecture->base ?? $criteres);
        $villes = $sites->total() || $possibles || $pistes ? [] : array_slice($localites->villes($localites->tous()), 0, 4);
        $indexable = ! Arr::except($criteres->valeurs, ['page']);
        $page = $sites->currentPage();
        $canonique = AdressesPubliques::absolue('ecoles/'.($indexable && $page > 1 ? '?page='.$page : ''));
        $titre = 'Écoles et formations au Congo-Brazzaville'.($page > 1 ? ' · Page '.$page : '');
        $description = 'Trouvez les établissements par ville, quartier, formation ou niveau. Consultez leurs cours, les frais publiés et les repères avant de vous déplacer.';
        $mesure = $criteres->carte()
            ? MesureTrafic::VisiteCarte
            : (Arr::except($criteres->valeurs, ['page']) !== [] ? MesureTrafic::Recherche : MesureTrafic::VisiteAnnuaire);
        // Une recherche se compte une fois : ni à la page suivante, ni quand la carte s'ouvre.
        $mots = $mesure === MesureTrafic::Recherche && $page === 1 ? MotsDeRecherche::lire($lus, $filtres) : null;
        $request->attributes->set('mesure_trafic', [$mesure, null, $mots === null ? null : $mots + ['trouve' => $sites->total() > 0]]);

        return view('annuaire', compact('sites', 'niveaux', 'filtres', 'autres', 'possibles', 'pistes', 'villes', 'criteres', 'lus', 'canonique', 'indexable', 'titre', 'description'));
    }
}
