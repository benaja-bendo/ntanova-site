<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Recherche\TexteRecherche;
use App\Actions\Rubriques\PublierRubrique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Support\MessageDeSuivi;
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
            'statut' => 'nullable|in:en_cours,ecole,refusees,a_verifier,tous',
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

        $statutsEnCours = $relecture ? CampusSectionProposal::EN_COURS : ['acceptee', 'confirmee'];
        $statutsAdmis = match ($statutFiltre) {
            'a_verifier' => CampusSectionProposal::A_VERIFIER,
            'ecole' => ['a_confirmer', 'sans_reponse'],
            'refusees' => ['refusee'],
            'tous' => [...$statutsEnCours, ...CampusSectionProposal::A_VERIFIER],
            // Ce qui attend l'école n'attend pas NTanova : le chiffre reste celui du pilotage.
            default => array_diff($statutsEnCours, ['a_confirmer']),
        };

        $traitee = CampusSectionProposal::query()->with('campus.institution')->find($request->session()->get(MessageDeSuivi::TRAITEE));
        $aSuivre = CampusSectionProposal::query()->whereKeyNot($traitee?->id)
            ->whereIn('status', $statutsAdmis)
            ->when(in_array($statutFiltre, ['ecole', 'refusees'], true), fn ($q) => $q->whereNotNull('confirmation_due_at'))
            ->with('campus.institution')
            ->whereHas('campus', fn (Builder $q) => $this->trouver($q, $recherche))
            ->when($rubrique !== '', fn ($q) => $q->where('section', $rubrique))
            ->when($urgentSeulement, fn ($q) => $q->where('urgent', true));
        // Ce qui se vérifie tout seul, ou attend l'école, n'est pas à traiter ici, quel que soit le filtre.
        $reste = $traitee ? (clone $aSuivre)->whereNotIn('status', ['a_confirmer', ...CampusSectionProposal::A_VERIFIER])->count() : 0;
        $propositions = $aSuivre->orderByDesc('urgent')
            ->orderByRaw("case when status in ('acceptee', 'confirmee') then 0 when status in ('envoyee', 'refusee', 'sans_reponse') then 1 when status = 'echec' then 2 when status = 'diffusee' then 3 when status = 'a_confirmer' then 5 else 4 end")
            ->orderBy('id')->paginate(12)->appends($paramsFiltres);

        return view('rubriques.admin', compact('sites', 'recherche', 'rubrique', 'urgentSeulement', 'statutFiltre', 'traitee', 'reste', 'propositions', 'relecture', 'publication', 'representation') + [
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
            ->whereRaw('public_number::text = ?', [TexteRecherche::numero($recherche)])
            ->orWhereHas('institution', fn ($ecole) => $ecole->where('name', 'ilike', '%'.$recherche.'%'))));
    }

    public function publier(Request $request, string $site, string $proposition, PublierRubrique $publier): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1']);
        $publier->handle($request->user(), $site, $proposition, (int) $champs['revision']);

        return $this->publiee(to_route('admin.rubriques.index'), $proposition);
    }

    public function publierFondateur(Request $request, string $site, string $proposition, PublierRubrique $publier): RedirectResponse
    {
        $champs = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'motif' => ['required', 'string', 'min:3', 'max:500'],
            'confirmer' => ['accepted'],
        ], [
            'confirmer.accepted' => 'Coche la confirmation pour publier cette correction.',
        ]);

        try {
            $publier->publierParFondateur($request->user(), $site, $proposition, (int) $champs['revision'], $champs['motif']);
        } catch (ValidationException $erreur) {
            return back()->withInput()->withErrors($erreur->validator);
        }

        return $this->publiee(back(), $proposition);
    }

    private function publiee(RedirectResponse $retour, string $proposition): RedirectResponse
    {
        $retrait = CampusSectionProposal::query()->whereKey($proposition)->value('operation') === 'retirer';

        return $retour->with('status', MessageDeSuivi::apresPublication($retrait))->with(MessageDeSuivi::TRAITEE, $proposition);
    }
}
