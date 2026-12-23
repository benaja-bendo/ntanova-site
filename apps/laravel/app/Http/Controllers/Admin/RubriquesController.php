<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Rubriques\PublierRubrique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class RubriquesController extends Controller
{
    public function index(Request $request, VerifierRepresentationSite $representation): View
    {
        $acteur = $request->user();
        $relecture = $acteur->peutEnInterne('relire');
        $publication = $acteur->peutEnInterne('publier');
        abort_unless($relecture || $publication, 403);

        $champs = $request->validate([
            'recherche' => 'nullable|string|max:100',
            'rubrique' => 'nullable|in:'.implode(',', array_keys(CampusSectionProposal::TOUTES_RUBRIQUES)),
            'urgent' => 'nullable|boolean',
            'statut' => 'nullable|in:en_cours,a_verifier,tous',
        ]);
        $recherche = $champs['recherche'] ?? '';
        $rubrique = $champs['rubrique'] ?? '';
        $urgentSeulement = (bool) ($champs['urgent'] ?? false);
        $statutFiltre = $champs['statut'] ?? ($urgentSeulement ? 'tous' : 'en_cours');

        $paramsFiltres = array_filter([
            'recherche' => $recherche !== '' ? $recherche : null,
            'rubrique' => $rubrique !== '' ? $rubrique : null,
            'urgent' => $urgentSeulement ? 1 : null,
            'statut' => $statutFiltre !== ($urgentSeulement ? 'tous' : 'en_cours') ? $statutFiltre : null,
        ], fn (mixed $v): bool => $v !== null);

        $sites = $relecture ? $this->trouver(Campus::query(), $recherche)->with('institution:id,name')
            ->orderByRaw('public_number is null')->orderBy('public_number')->orderBy('id')
            ->paginate(10, ['*'], 'ecoles')->appends($paramsFiltres) : null;

        $statutsEnCours = $relecture ? CampusSectionProposal::EN_COURS : ['acceptee'];
        $statutsAdmis = match ($statutFiltre) {
            'a_verifier' => CampusSectionProposal::A_VERIFIER,
            'tous' => [...$statutsEnCours, ...CampusSectionProposal::A_VERIFIER],
            default => $statutsEnCours,
        };

        $propositions = CampusSectionProposal::query()
            ->whereIn('status', $statutsAdmis)
            ->with('campus.institution')
            ->whereHas('campus', fn (Builder $q) => $this->trouver($q, $recherche))
            ->when($rubrique !== '', fn ($q) => $q->where('section', $rubrique))
            ->when($urgentSeulement, fn ($q) => $q->where('urgent', true))
            ->orderByDesc('urgent')
            ->orderByRaw("case when status = 'acceptee' then 0 when status = 'envoyee' then 1 when status = 'echec' then 2 when status = 'diffusee' then 3 else 4 end")
            ->orderBy('id')->paginate(12)->appends($paramsFiltres);

        return view('rubriques.admin', compact('sites', 'recherche', 'rubrique', 'urgentSeulement', 'statutFiltre', 'propositions', 'relecture', 'publication', 'representation') + [
            'decision' => $acteur->peutEnInterne('decider'),
            'peutPublierFondateur' => $acteur->peutEnInterne('publier_sans_compte'),
            'mandat' => null,
        ]);
    }

    /**
     * Les sites actifs dont le nom ou le numéro correspond ; tous sans recherche.
     *
     * @param  Builder<Campus>  $sites
     * @return Builder<Campus>
     */
    private function trouver(Builder $sites, string $recherche): Builder
    {
        return $sites->active()->when($recherche !== '', fn ($q) => $q->where(fn ($choix) => $choix
            ->whereRaw('public_number::text = ?', [$recherche])
            ->orWhereHas('institution', fn ($ecole) => $ecole->where('name', 'ilike', '%'.$recherche.'%'))));
    }

    public function publier(Request $request, string $site, string $proposition, PublierRubrique $publier): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1']);
        $publier->handle($request->user(), $site, $proposition, (int) $champs['revision']);

        return to_route('admin.rubriques.index')->with('status', 'Mise en ligne enregistrée. La page publique se vérifie toute seule dans les cinq minutes.');
    }

    public function publierFondateur(Request $request, string $site, string $proposition, PublierRubrique $publier): RedirectResponse
    {
        $champs = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'motif' => ['required', 'string', 'min:3', 'max:500'],
            'confirmer' => ['accepted'],
        ], [
            'confirmer.accepted' => 'Cochez la confirmation pour publier cette correction.',
        ]);

        try {
            $publier->publierParFondateur($request->user(), $site, $proposition, (int) $champs['revision'], $champs['motif']);
        } catch (ValidationException $erreur) {
            return back()->withInput()->withErrors($erreur->validator);
        }

        return back()->with('status', 'Correction publiée. La page publique se vérifie toute seule dans les cinq minutes.');
    }
}
