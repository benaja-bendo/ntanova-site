<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\EtatPriveDuSite;
use App\Actions\Gouvernance\NommerDirection;
use App\Actions\Gouvernance\TableauGouvernance;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Gouvernance\TraiterPropriete;
use App\Http\Controllers\Controller;
use App\Http\Requests\NominationRequest;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Support\DatesScolaires;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GouvernanceController extends Controller
{
    public function index(Request $request): View
    {
        $nom = $request->validate(['nom' => 'nullable|string|max:200'])['nom'] ?? null;
        $ecoles = Institution::query()->when($nom, fn ($q) => $q->whereRaw('strpos(lower(name), lower(?)) > 0', [$nom]))
            ->withExists(['memberships as vacance' => fn ($q) => $q->vacances()])
            ->orderByDesc('vacance')->orderBy('name')->orderBy('id')->paginate(15)->withQueryString();

        return view('admin.gouvernances', compact('ecoles', 'nom'));
    }

    public function voir(Request $request, Institution $ecole, TableauGouvernance $tableau): View
    {
        $visee = Place::visee($request, 'gouvernance');
        $donnees = $tableau->handle($ecole);

        return view('admin.gouvernance', ['visee' => $visee, 'dossiers' => $donnees['dossiers']->sortBy(fn (GovernanceCase $cas): bool => $cas->id !== $visee)] + $donnees);
    }

    public function verifier(Request $request, Institution $ecole, TraiterPropriete $action): RedirectResponse
    {
        $champs = $request->validate(['email' => 'required|email|max:254', 'site' => 'nullable|uuid', 'canal' => 'required|in:appel,sur_place,ecrit',
            'date' => 'required|date_format:Y-m-d|before_or_equal:'.DatesScolaires::aujourdhui(), 'note' => 'required|string|min:3|max:300', 'confirmation' => 'accepted'],
            ['date.before_or_equal' => DatesScolaires::FUTUR]);
        $action->verifier($request->user(), $ecole->id, $champs);

        return back()->with('status', 'Titre vérifié. La personne doit encore confirmer depuis Mon compte.');
    }

    public function terminer(Request $request, Institution $ecole, string $titre, TraiterPropriete $action): RedirectResponse
    {
        $action->terminer($request->user(), $ecole->id, $titre, $this->motif($request));

        return back()->with('status', 'Titre clos. Les autres mandats sont inchangés.');
    }

    public function nommer(NominationRequest $request, Institution $ecole, NommerDirection $action): RedirectResponse
    {
        $action->handle($request->user(), $ecole, $request->validated());

        return back()->with('status', 'Nomination enregistrée. L’invitation attend une réponse.');
    }

    public function ouvrir(Request $request, Institution $ecole, TraiterLitige $action): RedirectResponse
    {
        $champs = $request->validate(['site' => 'nullable|uuid']);
        $action->ouvrir($request->user(), $ecole->id, $champs['site'] ?? null, $this->motif($request));

        return back()->with('status', 'Nomination gelée sur le périmètre contesté.');
    }

    public function clore(Request $request, Institution $ecole, string $cas, TraiterLitige $action): RedirectResponse
    {
        $action->clore($request->user(), $ecole->id, $cas, $this->motif($request));

        return back()->with('status', 'Dossier clos. Une nouvelle nomination demandera une décision distincte.');
    }

    public function espace(Request $request, Institution $ecole, string $site, EtatPriveDuSite $action): RedirectResponse
    {
        $champs = $request->validate(['initial' => 'required|in:a_verifier,ouvert,suspendu', 'statut' => 'required|in:ouvert,suspendu']);
        $action->handle($request->user(), $ecole->id, $site, $champs['initial'], $champs['statut'], $this->motif($request));

        return back()->with('status', 'État de l’espace privé modifié. La publication reste inchangée.');
    }

    private function motif(Request $request): string
    {
        return $request->validate(['motif' => 'required|string|min:3|max:500'])['motif'];
    }
}
