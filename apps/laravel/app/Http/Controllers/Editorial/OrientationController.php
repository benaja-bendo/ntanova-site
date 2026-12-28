<?php

namespace App\Http\Controllers\Editorial;

use App\Actions\Editorial\ExplorerDomaine;
use App\Actions\Editorial\GuiderOrientation;
use App\Actions\Editorial\Orienter;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class OrientationController extends Controller
{
    public function __invoke(Orienter $orienter): View
    {
        return view('editorial.orientation', $orienter->handle());
    }

    public function domaines(Orienter $orienter): View
    {
        $offres = $orienter->offres();

        return view('editorial.domaines', ['groupes' => $orienter->groupes($offres), 'autres' => (int) ($offres['domaines']['autre']->sites ?? 0)]);
    }

    public function domaine(Request $request, string $domaine, ExplorerDomaine $explorer): View|Response|RedirectResponse
    {
        abort_unless(config()->has('orientation.domaines.'.$domaine), 404);
        $ville = $request->query('ville');
        abort_unless($ville === null || (is_string($ville) && mb_strlen($ville) <= 120), 400);
        try {
            $page = $explorer->handle($domaine, $ville);
        } catch (QueryException $panne) {
            report($panne);

            return response()->view('editorial.domaine-indisponible', ['titre' => Orienter::libelle($domaine), 'dessin' => $explorer->dessin($domaine)], 503);
        }

        // La ville choisie a des formations : la liste filtrée répond mieux que cette page.
        return $page['demandeeAvecOffres'] ? redirect()->to($page['demandeeAvecOffres']) : view('editorial.domaine', $page);
    }

    public function guide(string $guide, GuiderOrientation $guider): View
    {
        return view('editorial.guide-orientation', $guider->handle($guide) + ['guide' => $guide]);
    }
}
