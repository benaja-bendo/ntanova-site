<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Gouvernance\NommerDirection;
use App\Actions\Gouvernance\TableauGouvernance;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Gouvernance\TraiterPropriete;
use App\Http\Controllers\Controller;
use App\Http\Requests\NominationRequest;
use App\Models\SchoolOwnership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PromoteurController extends Controller
{
    public function accepter(Request $request, string $titre, TraiterPropriete $action): RedirectResponse
    {
        $action->confirmer($request->user(), $titre);

        return redirect()->route('mon-compte')->with('status', 'Fonction confirmée. Choisissez votre établissement pour y accéder.');
    }

    public function voir(Request $request, string $titre, TableauGouvernance $tableau): View
    {
        $droit = $this->titre($request, $titre);

        return view('ecole.promoteur', $tableau->handle($droit->institution, $droit));
    }

    public function nommer(NominationRequest $request, string $titre, NommerDirection $action): RedirectResponse
    {
        $droit = $this->titre($request, $titre);
        $action->handle($request->user(), $droit->institution, $request->validated(), $droit);

        return back()->with('status', 'Désignation enregistrée. La personne doit accepter avec son compte.');
    }

    public function ouvrir(Request $request, string $titre, TraiterLitige $action): RedirectResponse
    {
        $droit = $this->titre($request, $titre);
        $champs = $request->validate(['site' => 'nullable|uuid', 'motif' => 'required|string|min:3|max:500'], attributes: ['motif' => '« Qui n’est pas d’accord, et sur quoi »']);
        $action->ouvrir($request->user(), $droit->institution_id, $champs['site'] ?? null, $champs['motif'], $droit->id);

        return back()->with('status', 'Désaccord signalé à NTanova. Toute nomination sur ce périmètre est gelée.');
    }

    private function titre(Request $request, string $id): SchoolOwnership
    {
        return SchoolOwnership::query()->enExercice()->where('user_id', $request->user()->id)->with('institution')->findOrFail($id);
    }
}
