<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Scolarite\AutoriserArchive;
use App\Actions\Scolarite\CorrigerArchive;
use App\Actions\Scolarite\PerimetreScolaire;
use App\Enums\PermissionEcole;
use App\Http\Controllers\Controller;
use App\Models\AcademicLink;
use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ArchivesController extends Controller
{
    public function gestion(Request $request, string $mandat, string $site, PerimetreScolaire $perimetre): View
    {
        [$choix,$lieu] = $perimetre->exiger($request->user(), $mandat, $site, PermissionEcole::GererArchives);
        $anciens = AcademicLink::query()->anciens()->where('campus_id', $site)->where('user_id', '!=', $request->user()->id)
            ->with(['user:id,name,email', 'inscription.dossier', 'inscription.documents' => fn ($q) => $q->valides()])
            ->orderByDesc('id')->paginate(10, ['*'], 'liens')->withQueryString();
        $autorisations = ArchiveGrant::query()->valides()->whereIn('academic_link_id', $anciens->pluck('id'))->get()->keyBy('academic_document_id');
        $corrections = ArchiveCorrection::query()->whereNull('decided_at')
            ->whereHas('autorisation', fn ($q) => $q->where('user_id', '!=', $request->user()->id)->whereHas('inscription', fn ($i) => $i->where('campus_id', $site)))
            ->with(['autorisation.document', 'autorisation.inscription.dossier'])->orderBy('id')->paginate(10, ['*'], 'corrections')->withQueryString();
        foreach ($corrections as $demande) {
            $ancien = $demande->autorisation;
            $demande->setRelation('possibilites', ArchiveGrant::query()->valides()->where('enrollment_id', $ancien->enrollment_id)
                ->where('user_id', $ancien->user_id)->where('academic_document_id', '!=', $ancien->academic_document_id)
                ->where('granted_at', '>=', $demande->created_at)->with('document')->get());
        }

        return view('archives.gestion', ['mandat' => $choix, 'site' => $lieu, ...compact('anciens', 'autorisations', 'corrections')]);
    }

    public function accorder(Request $request, string $mandat, string $site, string $lien, string $document, AutoriserArchive $action): RedirectResponse
    {
        $champs = $request->validate(['fin' => 'required|date_format:Y-m-d', 'confirmation' => 'accepted']);
        $action->accorder($request->user(), $mandat, $site, $lien, $document, $champs['fin']);

        return back()->with('status', 'Ce seul document est autorisé jusqu’à la date choisie.');
    }

    public function retirer(Request $request, string $mandat, string $site, string $acces, AutoriserArchive $action): RedirectResponse
    {
        $request->validate(['confirmation' => 'accepted']);
        $action->retirer($request->user(), $mandat, $site, $acces);

        return back()->with('status', 'L’ancien lien ne permet plus de lire le document.');
    }

    public function repondre(Request $request, string $mandat, string $site, string $demande, CorrigerArchive $action): RedirectResponse
    {
        $champs = $request->validate(['decision' => ['required', Rule::in(array_keys(ArchiveCorrection::REPONSES))],
            'autorisation' => 'required_if:decision,remplace|nullable|uuid', 'confirmation' => 'accepted']);
        $action->repondre($request->user(), $mandat, $site, $demande, $champs['decision'], $champs['autorisation'] ?? null);

        return back()->with('status', 'Réponse enregistrée.');
    }
}
