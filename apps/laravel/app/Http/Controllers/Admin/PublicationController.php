<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pages\PublierHoraires;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PublicationController extends Controller
{
    public function index(Request $request): View
    {
        $sites = Campus::query()->whereHas('institution')->with('institution')->orderBy('updated_at', 'desc')->orderBy('id')->paginate(15)->withQueryString();

        return view('admin.publication', [
            'propositions' => PageProposal::query()->with('campus.institution')->whereHas('campus.institution')
                ->whereIn('status', ['acceptee', 'diffusee', 'echec'])->where('author_id', '!=', $request->user()->id)
                ->oldest()->orderBy('id')->paginate(10, ['*'], 'envois')->withQueryString(),
            'sites' => $sites, 'fermees' => ChangerPublication::fermera($sites->pluck('id')->values()->all()),
        ]);
    }

    public function publier(Request $request, string $proposition, PublierHoraires $publier): RedirectResponse
    {
        $revision = $request->validate(['revision' => 'required|integer|min:1'])['revision'];
        $publier->handle($request->user(), $proposition, (int) $revision);

        // Publiés depuis l'écran qui relit les horaires, on y revient ; sinon, sur la liste des publications.
        $relecture = $request->user()->peutEnInterne('relire') && strtok(url()->previous(), '?#') === route('admin.relecture');

        return to_route($relecture ? 'admin.relecture' : 'admin.publication.index')->with('status', MessageDeSuivi::apresPublication())->with(MessageDeSuivi::TRAITEE, $proposition);
    }

    public function retirer(Request $request, string $site, ChangerPublication $action): RedirectResponse
    {
        return $this->changer($request, $site, $action, true);
    }

    public function reprendre(Request $request, string $site, ChangerPublication $action): RedirectResponse
    {
        return $this->changer($request, $site, $action, false);
    }

    private function changer(Request $request, string $site, ChangerPublication $action, bool $retirer): RedirectResponse
    {
        $champs = $request->validate(['version' => 'required|integer|min:0', 'motif' => 'required|string|max:500'], ['motif.required' => 'Écris pourquoi.']);
        $action->handle($request->user(), $site, (int) $champs['version'], $champs['motif'], $retirer);

        return redirect()->route('admin.publication.index')->with('status', $retirer ? 'Page retirée. Les familles ne la voient plus. Si l’école a un compte, elle le garde.' : 'Page reprise en brouillon. Complète-la avant de la remettre en ligne.');
    }
}
