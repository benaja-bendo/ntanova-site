<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\LireReleve;
use App\Actions\Ecoles\RapprocherReleve;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Rubriques\ElementRubrique;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PublicationBrouillonController extends Controller
{
    public function __construct(private PublierBrouillon $action) {}

    public function voir(Request $request, string $site, LireReleve $lire, ElementRubrique $element, VerifierRepresentationSite $representation): View
    {
        $campus = Campus::query()->active()->with('institution')->findOrFail($site);
        $diagnostic = $this->action->diagnostiquer($campus);
        $propositions = CampusPublicationProposal::query()
            ->where('campus_id', $campus->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();
        $rapport = $diagnostic['rapports']->where('origin', 'relais')->last();
        $preparee = $propositions->first(fn (CampusPublicationProposal $p): bool => in_array($p->status, CampusPublicationProposal::OUVERTES, true));
        // Les demandes retenues, telles qu'elles étaient : si l'une a changé, ou le brouillon, il faut préparer de nouveau.
        $retenues = collect($preparee->snapshot['propositions'] ?? [])->map(fn (array $retenue): ?CampusSectionProposal => $diagnostic['propositions_admissibles']
            ->first(fn (CampusSectionProposal $p): bool => $p->id === $retenue['id'] && $p->revision === (int) $retenue['revision']));
        $depassee = $preparee && ($preparee->base_version !== $campus->page_version || $retenues->contains(null));

        return view('admin.publication-brouillon', [
            'site' => $campus,
            'preparee' => $depassee ? null : $preparee,
            'depassee' => $depassee,
            'retenues' => $depassee ? collect() : $retenues,
            'fiche' => $element->fiche($campus, $depassee ? [] : $retenues),
            // La source, la date et le motif viennent du relevé : rien n'est redemandé.
            'releve' => $rapport ? ['reference' => RapprocherReleve::reference($rapport)] + $lire->handle($rapport) : null,
            'formationsAConfirmer' => ProgramProposal::query()->where('campus_id', $campus->id)->whereIn('status', ProgramProposal::EN_PREPARATION)->exists(),
            'diagnostic' => $diagnostic,
            'aUnCompte' => $representation->aUnCompte($campus),
            'propositions' => $propositions,
            'peutLireReleves' => $request->user()->peutEnInterne('decider'),
            'peutPublierFondateur' => $request->user()->peutEnInterne('publier_sans_compte'),
            'peutDeciderEtPublier' => $request->user()->peutEnInterne('decider') && $request->user()->peutEnInterne('publier'),
        ]);
    }

    public function preparer(Request $request, string $site): RedirectResponse
    {
        try {
            $preparee = $this->action->preparer($request->user(), $site, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withInput()->withErrors($erreur->validator);
        }

        RetourATraiter::remplacer($request, 'premiere.'.$preparee->id);

        return to_route('admin.catalogue.publier.voir', $site)
            ->with('status', 'Publication préparée. Rien n’est encore en ligne : '.($this->action->publieSeul($request->user(), $preparee->campus) ? 'relis ce que dira la page, puis publie.' : 'une autre personne doit relire la page et la publier.'));
    }

    public function decider(Request $request, string $site, string $proposition): RedirectResponse
    {
        $champs = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'confirmer' => ['accepted'],
            'mode_fondateur' => ['nullable', 'boolean'],
        ], [
            'confirmer.accepted' => 'Coche la confirmation pour publier cette page.',
        ]);

        try {
            $publie = $this->action->deciderEtPublier(
                $request->user(),
                $proposition,
                (int) $champs['revision'],
                (bool) ($champs['mode_fondateur'] ?? false),
            );
        } catch (ValidationException $erreur) {
            return to_route('admin.catalogue.publier.voir', $site)->withErrors($erreur->validator);
        }

        return to_route('admin.catalogue.index')
            ->with('status', 'Première publication effectuée (nº '.$publie->public_number.'). La page publique se vérifie toute seule dans les cinq minutes.');
    }

    public function constater(Request $request, string $site, string $proposition, ConstaterPublicationBrouillon $constater): RedirectResponse
    {
        $acteur = $request->user();
        abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);

        $item = CampusPublicationProposal::query()
            ->where('campus_id', $site)
            ->findOrFail($proposition);

        $constater->handle($item);

        return back()->with('status', $item->refresh()->etat().'.');
    }
}
