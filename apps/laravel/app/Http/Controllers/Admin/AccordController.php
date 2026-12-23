<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\AccordDePublication;
use App\Http\Controllers\Controller;
use App\Models\PublicationAgreement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccordController extends Controller
{
    public function index(Request $request): View
    {
        $agent = $request->user();
        $decider = $agent->peutEnInterne('decider');
        $publier = $agent->peutEnInterne('publier');
        abort_unless($decider || $publier, 403);
        $etats = [...($decider ? ['soumis'] : []), ...($publier ? ['verifie', ...PublicationAgreement::EN_LIGNE] : [])];

        return view('admin.accords', ['accords' => PublicationAgreement::query()->where('author_id', '!=', $agent->id)
            ->whereIn('status', $etats)->whereHas('campus.institution')->with('campus.institution')
            ->orderByRaw("case when status='constate' then 1 else 0 end")->orderByDesc('id')->paginate(15)]);
    }

    public function traiter(Request $request, string $id, AccordDePublication $action): RedirectResponse
    {
        $permission = in_array($request->input('geste'), ['publier', 'retirer'], true) ? 'publier' : 'decider';
        abort_unless($request->user()->peutEnInterne($permission), 403);
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'geste' => 'required|in:verifier,publier,refuser,retirer',
            'motif' => 'required_if:geste,refuser,retirer|nullable|string|max:300']);
        $action->traiter($request->user(), $id, $champs['geste'], $request->integer('revision'), $champs['motif'] ?? null);

        return to_route('admin.accords')->with('status', match ($champs['geste']) {
            'publier' => 'Version publiée. La page publique se vérifie toute seule dans les cinq minutes.',
            'verifier' => 'Accord vérifié. La publication reste à faire.',
            'retirer' => 'Version retirée de la fiche.',
            'refuser' => 'Proposition refusée.',
            default => abort(422),
        });
    }
}
