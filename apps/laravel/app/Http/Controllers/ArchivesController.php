<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\CorrigerArchive;
use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ArchivesController extends Controller
{
    public function voir(Request $request, string $ecole): View
    {
        $liste = ArchiveGrant::query()->accessibles($request->user())
            ->whereHas('inscription', fn ($i) => $i->where('institution_id', $ecole))
            ->with(['document', 'inscription.campus.institution', 'attente'])->orderBy('expires_at')->get();
        abort_if($liste->isEmpty(), 404);

        return view('archives.voir', ['archives' => $liste, 'ecole' => $liste->first()->inscription->campus->institution]);
    }

    public function document(Request $request, string $acces): Response
    {
        $autorisation = ArchiveGrant::query()->accessibles($request->user())->findOrFail($acces);

        return $autorisation->document()->valides()->firstOrFail()->telecharger($request->user(), 'archives');
    }

    public function demander(Request $request, string $acces, CorrigerArchive $action): RedirectResponse
    {
        $champs = $request->validate(['motif' => 'required|string|max:300']);
        $action->demander($request->user(), $acces, $champs['motif']);

        return to_route('archives.suivi')->with('status', 'Demande transmise à l’école. Votre inscription reste close.');
    }

    public function suivi(Request $request): View
    {
        // Les réponses restent consultables après expiration, sans le document ni son titre.
        $demandes = ArchiveCorrection::query()->whereHas('autorisation', fn ($a) => $a->where('user_id', $request->user()->id))
            ->with('autorisation.inscription.campus.institution')->orderByDesc('id')->paginate(10);

        return view('archives.suivi', compact('demandes'));
    }
}
