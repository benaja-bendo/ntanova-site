<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Recherche\TexteRecherche;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\ProgramProposal;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FormationsController extends Controller
{
    public function index(Request $request, VerifierRepresentationSite $representation): View
    {
        $acteur = $request->user();
        $relecture = $acteur->peutEnInterne('relire');
        $publication = $acteur->peutEnInterne('publier');
        abort_unless($relecture || $publication, 403);
        $recherche = $request->validate(['recherche' => 'nullable|string|max:100'])['recherche'] ?? '';
        $sites = $relecture ? Campus::query()->publiques()->ouvert()->with('institution:id,name')
            ->when($recherche !== '', fn ($q) => $q->where(fn ($choix) => $choix
                ->whereRaw('public_number::text = ?', [TexteRecherche::numero($recherche)])
                ->orWhereHas('institution', fn ($ecole) => $ecole->where('name', 'ilike', '%'.$recherche.'%'))))
            ->orderBy('public_number')->paginate(10, ['*'], 'ecoles')->appends(['recherche' => $recherche]) : null;
        $traitee = ProgramProposal::query()->with(['campus.institution', 'formation'])->find($request->session()->get(MessageDeSuivi::TRAITEE));
        $aSuivre = ProgramProposal::query()->aSuivre()->whereKeyNot($traitee?->id)->with(['campus.institution', 'formation'])
            ->whereHas('campus', fn ($q) => $q->publiques()->ouvert())
            ->when(! $relecture, fn ($q) => $q->whereIn('status', ['acceptee', 'confirmee', ...ProgramProposal::A_VERIFIER]));
        // Ce qui se vérifie tout seul, ou attend l'école, n'est pas à traiter ici.
        $reste = $traitee ? (clone $aSuivre)->whereNotIn('status', ['a_confirmer', ...ProgramProposal::A_VERIFIER])->count() : 0;
        $propositions = $aSuivre->orderByRaw("case when status in ('acceptee', 'confirmee') then 0 when status = 'envoyee' then 1 when status = 'a_confirmer' then 3 else 2 end")
            ->orderBy('follow_up_on')->orderBy('id')->paginate(12)->appends(['recherche' => $recherche]);

        return view('formations.admin', compact('sites', 'recherche', 'traitee', 'reste', 'propositions', 'relecture', 'publication', 'representation') + [
            'decision' => $acteur->peutEnInterne('decider'), 'mandat' => null,
        ]);
    }

    public function publier(Request $request, string $site, string $proposition, PublierFormation $publier): RedirectResponse
    {
        $champs = $request->validate(['revision' => 'required|integer|min:1']);
        $publier->handle($request->user(), $site, $proposition, (int) $champs['revision']);

        $retrait = in_array(ProgramProposal::query()->whereKey($proposition)->value('operation'), ['retirer', 'retirer_groupe'], true);

        return to_route('admin.formations.index')->with('status', MessageDeSuivi::apresPublication($retrait))->with(MessageDeSuivi::TRAITEE, $proposition);
    }

    public function publierFondateur(Request $request, string $site, PublierFormation $publier): RedirectResponse
    {
        $retour = to_route('admin.formations.site', $site);
        try {
            $item = $publier->publierParFondateur($request->user(), $site, $request->string('preuve')->value());
        } catch (ValidationException $erreur) {
            return $retour->withErrors($erreur->validator);
        }
        RetourATraiter::naitre($request, 'formations.'.$item->id);

        return $retour->with('status', MessageDeSuivi::apresPublication(in_array($item->operation, ['retirer', 'retirer_groupe'], true)));
    }

    /** L'école a un compte : ce que NTanova vient de relire l'attend dans son espace. */
    public function envoyerEcole(Request $request, string $site, ProposerFormation $proposer): RedirectResponse
    {
        $retour = to_route('admin.formations.site', $site);
        try {
            $item = $proposer->envoyerAEcole($request->user(), $site, $request->string('preuve')->value());
        } catch (ValidationException $erreur) {
            return $retour->withErrors($erreur->validator);
        }
        RetourATraiter::naitre($request, 'formations.'.$item->id);

        return $retour->with('status', ProgramProposal::ENVOYEE);
    }
}
