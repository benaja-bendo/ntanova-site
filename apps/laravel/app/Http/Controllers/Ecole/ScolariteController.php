<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Scolarite\GererInscription;
use App\Actions\Scolarite\InstruireRattachement;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Http\Controllers\Controller;
use App\Http\Requests\InscriptionScolaireRequest;
use App\Models\AcademicLink;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use App\Support\ServicesScolaires;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ScolariteController extends Controller
{
    public function gestion(Request $request, string $mandat, string $site, PerimetreScolaire $perimetre): View
    {
        $compte = $request->user();
        $lieu = Campus::query()->ouvert()->findOrFail($site);
        $choix = SchoolMembership::query()->disponibles($compte)->covering($lieu)->findOrFail($mandat);
        $droits = $perimetre->droits($compte, $choix, $lieu);
        abort_unless($droits !== [], 404);
        $preparer = in_array(PermissionEcole::PreparerDossier->value, $droits, true);
        $decider = in_array(PermissionEcole::DeciderLien->value, $droits, true);
        $documents = in_array(PermissionEcole::GererDocuments->value, $droits, true);
        $demandes = $decider ? AcademicLink::query()->where('campus_id', $site)
            ->whereIn('kind', ServicesScolaires::actif('famille') ? ['etudiant', 'famille'] : ['etudiant'])
            ->whereIn('status', AcademicLink::OUVERTS)->with(['user:id,name,email', 'inscription.groupe'])
            ->orderByRaw("case when status='demande' then 0 else 1 end")->orderByDesc('id')->paginate(10, ['*'], 'liens')->withQueryString() : null;
        foreach ($demandes ?? [] as $lien) {
            if ($lien->status === 'demande') {
                $lien->setRelation('correspondances', Enrollment::query()->where('campus_id', $site)->where('school_year', $lien->school_year)
                    ->whereNull('closed_at')->where('ends_at', '>', now())->whereHas('dossier', fn ($q) => $q->where('reference', $lien->reference))
                    ->with(['groupe', 'dossier'])->get());
            }
        }
        $liste = Enrollment::query()->where('campus_id', $site)->with(['groupe', 'dossier'])
            ->when($documents, fn ($q) => $q->with(['documents' => fn ($q) => $q->valides()]))
            ->orderByDesc('id')->paginate(10, ['*'], 'inscriptions')->withQueryString();

        return view('scolarite.gestion', ['mandat' => $choix, 'site' => $lieu,
            'affecter' => SchoolMembership::query()->autorise($compte, PermissionEcole::AffecterProfesseur, $choix)->exists(), ...compact('preparer', 'decider', 'documents', 'demandes', 'liste')]);
    }

    public function inscrire(InscriptionScolaireRequest $request, string $mandat, string $site, GererInscription $action): RedirectResponse
    {
        $action->inscrire($request->user(), $mandat, $site, $request->validated());

        return back()->with('status', 'Inscription créée. Aucun compte n’y est encore rattaché.');
    }

    public function clore(Request $request, string $mandat, string $site, string $inscription, GererInscription $action): RedirectResponse
    {
        $request->validate(['confirmation' => 'accepted']);
        $action->clore($request->user(), $mandat, $site, $inscription);

        return back()->with('status', 'Inscription terminée. Les accès courants associés sont fermés.');
    }

    public function document(Request $request, string $mandat, string $site, string $inscription, GererInscription $action): RedirectResponse
    {
        $champs = $request->validate(['titre' => 'required|string|max:100', 'texte' => 'required|string|max:1200', 'fictif' => 'accepted']);
        $action->document($request->user(), $mandat, $site, $inscription, $champs['titre'], $champs['texte']);

        return back()->with('status', 'Document fictif validé pour cette inscription.');
    }

    public function retirerDocument(Request $request, string $mandat, string $site, string $document, GererInscription $action): RedirectResponse
    {
        $action->retirerDocument($request->user(), $mandat, $site, $document);

        return back()->with('status', 'Accès au document retiré.');
    }

    public function inviter(Request $request, string $mandat, string $site, string $inscription, InstruireRattachement $action): RedirectResponse
    {
        $champs = $request->validate(['email' => 'required|email|max:254', 'repondre_avant' => 'required|date_format:Y-m-d', 'methode' => 'required|string|max:40', 'verification' => 'accepted']);
        $action->inviter($request->user(), $mandat, $site, $inscription, $champs);

        return back()->with('status', 'Vérification enregistrée. La personne retrouve son invitation dans Mon compte.');
    }

    public function traiter(Request $request, string $mandat, string $site, string $lien, InstruireRattachement $action): RedirectResponse
    {
        $champs = $request->validate(['geste' => 'required|in:accepter,refuser,preciser,retirer',
            'inscription' => 'required_if:geste,accepter|nullable|uuid', 'revision' => 'required|integer|min:1',
            'message' => 'required_if:geste,refuser,preciser|nullable|string|max:300',
            'methode' => 'required_if:geste,accepter|nullable|string|max:40', 'verification' => 'accepted_if:geste,accepter']);
        $action->traiter($request->user(), $mandat, $site, $lien, $champs);

        return back()->with('status', 'Décision enregistrée pour cette demande.');
    }
}
