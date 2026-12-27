<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\ClassesDeLInscription;
use App\Actions\Scolarite\InstruireRattachement;
use App\Actions\Scolarite\ResultatsDuCours;
use App\Http\Requests\RattachementRequest;
use App\Models\AcademicLink;
use App\Models\Campus;
use App\Support\Demandes\Motif;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ScolariteController extends Controller
{
    public function demandes(Request $request): View
    {
        $role = $this->role($request);

        $sites = Campus::query()->publiques()->ouvert()->with('institution')->orderBy('public_number')->get();
        $choix = $request->validate(['numero' => 'nullable|digits:6']);
        $selection = isset($choix['numero']) ? $sites->firstWhere('public_number', (int) $choix['numero']) : null;
        abort_if(isset($choix['numero']) && ! $selection, 404);

        return view('scolarite.demandes', [
            'selection' => $selection?->id,
            'role' => $role,
            'sites' => $sites,
            'liens' => AcademicLink::query()->where('user_id', $request->user()->id)->where('kind', $role)
                ->whereHas('campus.institution')->with(['campus.institution', 'inscription.groupe', 'autorisationFamiliale', 'mandat' => fn ($q) => $q->open()])->orderByDesc('id')->paginate(10),
        ]);
    }

    public function demander(RattachementRequest $request, InstruireRattachement $action): RedirectResponse
    {
        $action->demander($request->user(), $request->validated(), $this->role($request));

        return back()->with('status', 'Demande enregistrée. Seule l’école peut confirmer le lien après vérification.');
    }

    public function repondre(Request $request, string $lien, InstruireRattachement $action): RedirectResponse
    {
        $champs = $request->validate(['geste' => 'required|in:retirer,repondre,accepter', 'revision' => 'required|integer|min:1',
            'message' => 'required_if:geste,repondre|nullable|string|max:300'],
            ['message.required_if' => '« '.Motif::REPONSE.' » est vide. Écrivez quelques mots, puis appuyez de nouveau.',
                'message.max' => '« '.Motif::REPONSE.' » est trop long : 300 caractères au plus.']);
        $action->repondre($request->user(), $lien, $champs, $this->role($request));

        return to_route($this->role($request) === 'etudiant' ? 'scolarite.demandes' : 'famille.demandes')->with('status', 'Décision enregistrée.');
    }

    public function etudiant(Request $request, string $lien, ResultatsDuCours $resultats, ClassesDeLInscription $classes): View
    {
        $actif = AcademicLink::query()->courants($request->user())->with(['campus.institution', 'inscription.groupe', 'inscription.dossier'])->findOrFail($lien);

        return view('scolarite.etudiant', ['lien' => $actif, ...$resultats->pourEtudiant($actif->inscription), 'changement' => $classes->dernierChangement(collect([$actif->enrollment_id]))->first(), 'documents' => $actif->inscription->documents()->valides()->get()]);
    }

    public function document(Request $request, string $lien, string $document): Response
    {
        $actif = AcademicLink::query()->courants($request->user())->findOrFail($lien);

        return $actif->inscription->documents()->valides()->findOrFail($document)->telecharger($request->user(), 'etudiant');
    }

    private function role(Request $request): string
    {
        return $request->routeIs('famille.*') ? 'famille' : 'etudiant';
    }
}
