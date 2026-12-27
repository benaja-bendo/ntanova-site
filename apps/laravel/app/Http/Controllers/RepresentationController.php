<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\DemanderRepresentation;
use App\Actions\Ecoles\TraiterRepresentation;
use App\Http\Requests\DemandeRepresentationRequest;
use App\Models\Campus;
use App\Models\RepresentationRequest;
use App\Models\SchoolReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RepresentationController extends Controller
{
    public function index(Request $request): View
    {
        $choix = $request->validate(['numero' => 'nullable|digits:6', 'signalement' => 'nullable|uuid']);
        $compte = $request->user();
        $declaration = isset($choix['signalement']) ? SchoolReport::query()->where('author_id', $compte->id)->where('origin', 'direction')->where('status', 'rattache')->findOrFail($choix['signalement']) : null;
        // Un espace privé fermé ne rend pas l'école introuvable : la page le dit, sans formulaire.
        $sites = Campus::query()->with('institution')->demandables();
        $site = $declaration ? $sites->findOrFail($declaration->campus_id) : (isset($choix['numero']) ? $sites->publiques()->where('public_number', $choix['numero'])->firstOrFail() : null);
        $demandes = RepresentationRequest::query()->where('user_id', $compte->id)->with(['campus.institution', 'invitation.membership.campus'])->latest()->orderBy('id')->paginate(10);

        return view('representation', compact('demandes', 'site', 'declaration'));
    }

    public function envoyer(DemandeRepresentationRequest $request, DemanderRepresentation $action): RedirectResponse
    {
        $action->handle($request->user(), $request->validated());

        return redirect()->route('representation.index')->with('status', 'Demande en examen. Aucun accès n’est encore ouvert.');
    }

    public function reagir(Request $request, string $id, TraiterRepresentation $action): RedirectResponse
    {
        $champs = $request->validate(['geste' => 'required|in:retirer,repondre', 'revision' => 'required|integer|min:1', 'message' => 'required_if:geste,repondre|nullable|string|max:500'], attributes: ['message' => '« Votre réponse »']);
        $action->handle($request->user(), $id, $champs, false);

        return redirect()->route('representation.index')->with('status', 'Demande mise à jour.');
    }
}
