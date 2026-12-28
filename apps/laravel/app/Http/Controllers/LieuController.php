<?php

namespace App\Http\Controllers;

use App\Actions\Pages\NiveauDePage;
use App\Actions\Recherche\ChercherSites;
use App\Actions\Recherche\Criteres;
use App\Actions\Recherche\LieuxPublics;
use App\Models\Campus;
use App\Support\AdressesPubliques;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class LieuController extends Controller
{
    public function villes(LieuxPublics $localites): View
    {
        $lieux = $localites->tous();
        $villes = $localites->villes($lieux);
        // Une fiche publiée sans ville connue n'entre dans aucun compteur ci-dessous : la page le dit.
        $sansVille = Campus::query()->publiques()->count() - array_sum(array_column($villes, 'total'));

        return view('villes', compact('lieux', 'villes', 'sansVille'));
    }

    public function voir(Request $request, string $chemin, LieuxPublics $localites, ChercherSites $recherche, NiveauDePage $calcul): View|RedirectResponse
    {
        $chemin = trim($chemin, '/');
        if ($chemin === 'congo') {
            return redirect()->to(AdressesPubliques::annuaire(), 301);
        }
        $lieux = $localites->tous();
        $villes = $localites->villes($lieux);
        $ancien = preg_match('#^(?:congo|tie-tie|ngoyo)(?:/|$)#', $chemin);
        if ($ancien) {
            // Les anciens liens imprimés d’établissements ont priorité sur les anciennes divisions.
            $site = Campus::query()->publiques()->whereIn('id', fn ($q) => $q->from('campus_aliases')
                ->select('campus_id')->where('address_path', $chemin))->first();
            if ($site) {
                return app(FicheController::class)->rediriger($site, $request);
            }
            $carte = str_contains($chemin, '/carte');
            $morceaux = array_values(array_filter(explode('/', explode('/carte', $chemin)[0])));
            if ($morceaux[0] === 'congo') {
                array_shift($morceaux);
                if (count($morceaux) > 1 && (isset($lieux[implode('/', array_slice($morceaux, 1))]) || $morceaux[0] === $morceaux[1])) {
                    array_shift($morceaux);
                }
            } else {
                array_unshift($morceaux, 'pointe-noire');
            }
            $cle = implode('/', $morceaux);
            abort_unless(isset($lieux[$cle]), 404);

            return redirect()->to($carte ? AdressesPubliques::annuaire([...$lieux[$cle]['criteres'], 'vue' => 'carte']) : AdressesPubliques::absolue($lieux[$cle]['lien']), 301);
        }
        abort_unless(isset($lieux[$chemin]), 404);
        $lieu = $lieux[$chemin];
        $secteurs = array_filter($lieux, fn ($enfant) => array_key_last($enfant['parents']) === $chemin && $enfant['total']);
        $criteres = new Criteres($lieu['criteres']);
        $page = $request->query('page', 1);
        abort_unless(is_numeric($page) && preg_match('/^[1-9]\d{0,4}$/D', (string) $page), 400);
        $sites = $recherche->requete($criteres)->avecLogo()->paginate(12, page: (int) $page)->onEachSide(1)->withPath($lieu['lien']);
        abort_if($sites->currentPage() > $sites->lastPage(), 404);
        $niveaux = $calcul->pour($sites->items());
        $canonique = AdressesPubliques::absolue($lieu['lien'].($page > 1 ? '?page='.$page : ''));
        $nom = implode(', ', [$lieu['nom'], ...array_reverse(array_values($lieu['parents']))]);
        $titre = 'Écoles et formations à '.$nom.($page > 1 ? ' · Page '.$page : '');
        $description = 'Consultez les fiches des établissements à '.$nom.', les repères, les cours et les frais publiés. Préparez votre visite au Congo-Brazzaville.';
        $elements = [];
        foreach (['/villes/' => 'Villes et quartiers', ...$this->ancetres($lieu['parents']), $lieu['lien'] => $lieu['nom']] as $lien => $libelle) {
            $elements[] = ['@type' => 'ListItem', 'position' => count($elements) + 1, 'name' => $libelle, 'item' => AdressesPubliques::absolue($lien)];
        }
        $donnees = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $elements];

        return view('lieu', compact('lieu', 'villes', 'secteurs', 'criteres', 'sites', 'niveaux', 'titre', 'description', 'canonique', 'donnees'));
    }

    /** @param array<string,string> $parents
     * @return array<string,string>
     */
    private function ancetres(array $parents): array
    {
        $resultat = [];
        foreach ($parents as $cle => $nom) {
            $resultat['/ecoles/'.$cle.'/'] = $nom;
        }

        return $resultat;
    }
}
