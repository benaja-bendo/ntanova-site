<?php

namespace App\Http\Controllers;

use App\Actions\Assistance\ExpliquerAcces;
use App\Actions\Assistance\SuivreDifficulte;
use App\Http\Requests\DemanderAssistanceRequest;
use App\Models\AccessCase;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AideController extends Controller
{
    public function index(Request $request, ExpliquerAcces $explication): View
    {
        $compte = $request->user();
        $verifie = $compte->hasVerifiedEmail();

        return view('aide', [
            'motif' => $request->query('motif'),
            'verifie' => $verifie, 'impacts' => $verifie ? $explication->impacts($compte) : [],
            'mandats' => $verifie ? $compte->schoolMemberships()->with(['campus', 'institution', 'fonction'])->orderByDesc('id')->get() : collect(),
            'invitations' => $verifie ? SchoolInvitation::query()->addressedTo($compte->email, $compte->id)
                ->with(['campus', 'institution'])->orderByDesc('id')->get() : collect(),
            'demandes' => AccessCase::query()->where('user_id', $compte->id)->with('campus')->orderByDesc('id')->paginate(10),
        ]);
    }

    public function ouvrir(DemanderAssistanceRequest $request, SuivreDifficulte $action): RedirectResponse
    {
        $action->ouvrir($request->user(), $request->validated());

        return to_route('aide.index')->with('status', 'Votre demande a été enregistrée. Retrouvez la réponse ici.');
    }

    public function retirer(Request $request, string $id, SuivreDifficulte $action): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1']);
        $action->agir($request->user(), $id, [...$champs, 'geste' => 'retirer'], 'auteur');

        return to_route('aide.index')->with('status', 'Demande retirée.');
    }
}
