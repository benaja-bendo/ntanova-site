<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\RecevoirSignalement;
use App\Actions\Relais\GererCandidature;
use App\Models\RelayApplication;
use App\Models\SchoolReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CandidatureController extends Controller
{
    public function index(Request $request): View
    {
        return view('candidature', ['demande' => RelayApplication::query()->where('user_id', $request->user()->id)
            ->orderByDesc('id')->first(), 'actif' => $request->user()->estRelais()]);
    }

    public function demander(Request $request, GererCandidature $action): RedirectResponse
    {
        $request->validate(['accord' => 'accepted']);
        $action->postuler($request->user());

        return to_route('candidature.index')->with('status', 'Candidature reçue.');
    }

    public function retirer(Request $request, string $demande, GererCandidature $action): RedirectResponse
    {
        $request->validate(['revision' => 'required|integer|min:1']);
        $action->traiter($request->user(), $demande, 'retirer', $request->integer('revision'));

        return to_route('candidature.index')->with('status', 'Candidature retirée.');
    }

    public function espace(Request $request): View
    {
        abort_unless($request->user()->estRelais(), 403);

        return view('relais', ['envoi' => Str::uuid(), 'fiches' => SchoolReport::query()->where('author_id', $request->user()->id)
            ->where('origin', 'relais')->orderByDesc('id')->paginate(10)]);
    }

    public function relever(Request $request, RecevoirSignalement $action): RedirectResponse
    {
        abort_unless($request->user()->estRelais(), 403);
        $champs = $request->validate(['proprietaire' => 'required|uuid']);
        $action->terrain($request->user(), $champs['proprietaire'], [
            ...$request->only(['nomEnseigne', 'typeEcole', 'repere', 'id', 'prisLe']), 'type' => 'releve', 'niveaux' => [],
        ]);

        return to_route('relais')->with('status', 'Relevé transmis pour examen.');
    }
}
