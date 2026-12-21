<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rubriques\PublierRubrique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class RubriquesController extends Controller
{
    public function index(Request $request): View
    {
        $acteur = $request->user();
        $relecture = $acteur->peutEnInterne('relire');
        $publication = $acteur->peutEnInterne('publier');
        abort_unless($relecture || $publication, 403);

        $champs = $request->validate([
            'recherche' => 'nullable|string|max:100',
            'rubrique' => 'nullable|in:'.implode(',', array_keys(CampusSectionProposal::TOUTES_RUBRIQUES)),
        ]);
        $recherche = $champs['recherche'] ?? '';
        $rubrique = $champs['rubrique'] ?? '';

        $sites = $relecture ? Campus::query()->publiques()->ouvert()->with('institution:id,name')
            ->when($recherche !== '', fn ($q) => $q->where(fn ($choix) => $choix
                ->whereRaw('public_number::text = ?', [$recherche])
                ->orWhereHas('institution', fn ($ecole) => $ecole->where('name', 'ilike', '%'.$recherche.'%'))))
            ->orderBy('public_number')->paginate(10, ['*'], 'ecoles')->appends(['recherche' => $recherche, 'rubrique' => $rubrique]) : null;

        $propositions = CampusSectionProposal::query()->aSuivre()->with('campus.institution')
            ->whereHas('campus', fn ($q) => $q->publiques()->ouvert())
            ->when($rubrique !== '', fn ($q) => $q->where('section', $rubrique))
            ->when(! $relecture, fn ($q) => $q->where('status', 'acceptee'))
            ->orderByDesc('urgent')
            ->orderByRaw("case when status = 'acceptee' then 0 when status = 'envoyee' then 1 else 2 end")
            ->orderBy('id')->paginate(12)->appends(['recherche' => $recherche, 'rubrique' => $rubrique]);

        return view('rubriques.admin', compact('sites', 'recherche', 'rubrique', 'propositions', 'relecture', 'publication') + [
            'decision' => $acteur->peutEnInterne('decider'),
            'mandat' => null,
        ]);
    }

    public function publier(Request $request, string $site, string $proposition, PublierRubrique $publier): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1']);
        $publier->handle($request->user(), $site, $proposition, (int) $champs['revision']);

        return to_route('admin.rubriques.index')->with('status', 'Mise en ligne enregistrée sur la page publique.');
    }
}
