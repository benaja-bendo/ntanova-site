<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\LireReleve;
use App\Actions\Ecoles\RapprocherReleve;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Pages\PublierBrouillon;
use App\Actions\Rubriques\ElementRubrique;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Support\Demandes\QuiAgit;
use App\Support\MotsDuDossier;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PublicationBrouillonController extends Controller
{
    public function __construct(private PublierBrouillon $action, private FaireConfirmerPage $confirmation) {}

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
        $aUnCompte = $representation->aUnCompte($campus);
        // Ce que l'école lira doit être tout ce qui est prêt : une rubrique arrivée depuis demande une nouvelle préparation.
        $depassee = $preparee && ($preparee->base_version !== $campus->page_version || $retenues->contains(null)
            || (($aUnCompte || $preparee->assistee()) && $this->confirmation->depassee($preparee, $campus)));
        $droits = $preparee ? $this->action->droits($request->user(), $preparee, $campus, $depassee) : null;
        // Le oui d'une personne dont l'accès a changé depuis ne vaut plus : même suite que pour une page changée.
        $depassee = (bool) ($droits['depassee'] ?? false);
        $idDepassee = $depassee ? $preparee?->id : null;
        $preparee = $depassee ? null : $preparee;

        // Une correction arrivée après la préparation n'est pas dans cette page : elle se dit avant le bouton, sans rien fermer.
        $connues = array_column([...($preparee->snapshot['propositions'] ?? []), ...($preparee->snapshot['propositions_exclues'] ?? [])], 'id');
        $arrivees = $preparee ? $diagnostic['propositions_admissibles']->reject(fn (CampusSectionProposal $p): bool => in_array($p->id, $connues, true)) : collect();

        return view('admin.publication-brouillon', [
            'arrivees' => $arrivees,
            'site' => $campus,
            'preparee' => $preparee,
            'qui' => $preparee ? QuiAgit::premiere($preparee, $request->user(), $droits) : null,
            'manque' => $preparee && $droits ? QuiAgit::pourquoiPasPublier($preparee, $request->user(), $droits) : null,
            // L'école a un compte, mais personne ne peut répondre : le bouton d'envoi ne servirait à rien.
            'personneNeRepond' => $preparee?->status === 'preparee' && ($droits['ecoleConfirmePage'] ?? false) && $this->confirmation->quiPeutRepondre($preparee, $campus)->isEmpty(),
            'reponse' => $propositions->first(fn (CampusPublicationProposal $p): bool => $p->assistee()),
            'depassee' => $depassee,
            'idDepassee' => $idDepassee,
            'retenues' => $depassee ? collect() : $retenues,
            'fiche' => $element->fiche($campus, $depassee ? [] : $retenues),
            // La source, la date et le motif viennent du relevé : rien n'est redemandé.
            'ecrit' => $this->dejaEcrit($propositions->first(), $campus),
            'releve' => $rapport ? ['reference' => RapprocherReleve::reference($rapport)] + $lire->handle($rapport) : null,
            'formationsAConfirmer' => ProgramProposal::query()->where('campus_id', $campus->id)->whereIn('status', ProgramProposal::EN_PREPARATION)->exists(),
            'diagnostic' => $diagnostic,
            'aUnCompte' => $aUnCompte,
            'propositions' => $propositions,
            'peutLireReleves' => $request->user()->peutEnInterne('decider'),
        ]);
    }

    /**
     * Ce que NTanova a déjà écrit pour cette page : la dernière préparation, sinon la source notée en ajoutant l'école.
     *
     * @return array<string, ?string>
     */
    private function dejaEcrit(?CampusPublicationProposal $derniere, Campus $site): array
    {
        // Une page déjà parue se justifie de nouveau : son ancienne raison ne vaut plus.
        if ($derniere && $derniere->published_at === null) {
            return ['source_date' => $derniere->source_date?->toDateString()] + $derniere->only(['source_origin', 'source_label', 'source_reference', 'scope_note', 'reason']);
        }
        // La note d'une fiche rangée avec celle-ci n'explique pas toute la page : elle ne se propose pas d'elle-même.
        $note = MotsDuDossier::notesPropres($site)->last() ?? [];

        return $derniere ? [] : ['source_origin' => $note['origin'] ?? null, 'source_label' => $note['source_label'] ?? null, 'source_reference' => $note['source_reference'] ?? null, 'source_date' => $note['source_date'] ?? null];
    }

    public function preparer(Request $request, string $site): RedirectResponse
    {
        try {
            $preparee = $this->action->preparer($request->user(), $site, $request->post());
        } catch (ValidationException $erreur) {
            // La liste a changé : elle se recoche en entier, sinon la nouvelle version resterait de côté sans un mot.
            $perimee = $erreur->validator->errors()->has('propositions');

            return back()->withInput($request->except($perimee ? ['propositions', 'propositions_soumises'] : []))->withErrors($erreur->validator);
        }

        RetourATraiter::remplacer($request, 'premiere.'.$preparee->id);

        return to_route('admin.catalogue.publier.voir', $site)
            ->with('status', 'Publication préparée. Rien n’est encore en ligne : relis ce que dira la page'.match (QuiAgit::premiere($preparee, $request->user(), $this->action->droits($request->user(), $preparee, $preparee->campus, false))->geste) {
                'publier_seul' => ', puis publie.',
                'envoyer' => ', puis envoie-la à l’école.',
                default => '.',
            });
    }

    public function envoyer(Request $request, string $site, string $proposition): RedirectResponse
    {
        $champs = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $this->confirmation->envoyer($request->user(), $site, $proposition, (int) $champs['revision']);

        return to_route('admin.catalogue.publier.voir', $site)->with('status', CampusPublicationProposal::PAGE_ENVOYEE);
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
            ->with('status', 'Page mise en ligne (nº '.$publie->public_number.'). La page publique se vérifie toute seule dans les cinq minutes.');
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
