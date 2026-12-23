<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Pages\ElementHoraires;
use App\Actions\Pages\ProposerHoraires;
use App\Actions\Pages\TraiterProposition;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\PageProposal;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class HorairesController extends Controller
{
    public function fiche(Request $request, string $mandat, string $site, ProposerHoraires $proposer, ElementHoraires $element): View|RedirectResponse
    {
        $compte = $request->user();
        $actif = SchoolMembership::query()->disponibles($compte)->with(['institution', 'campus'])->findOrFail($mandat);
        $campus = Campus::query()->visiblesPar($compte, $actif)->findOrFail($site);
        $peutProposer = $compte->can('propose', [$campus, $actif]);
        $apercu = null;
        if ($request->isMethod('POST')) {
            abort_unless($peutProposer, 403);
            $champs = $request->validate([
                'geste' => 'required|in:apercu,envoyer',
                'version' => 'required|integer|min:0',
                'envoi' => 'required|uuid',
                'horaires' => 'required|array|list|min:1|max:4',
                'horaires.*' => ['string', 'distinct:strict', Rule::in(array_keys(PageProposal::HORAIRES))],
            ], ['horaires.required' => 'Choisissez au moins un horaire.']);
            $apercu = PageProposal::normaliser($champs['horaires']);
            if ($champs['geste'] === 'envoyer') {
                $proposer->handle($compte, $mandat, $site, $champs['envoi'], (int) $champs['version'], $apercu);

                return redirect()->route('horaires.fiche', [$mandat, $site])->with('status', 'Votre envoi est enregistré. Retrouvez son état ci-dessous.');
            }
        }

        $enCours = PageProposal::query()->where('campus_id', $campus->id)->whereIn('status', PageProposal::EN_COURS)->first();

        return view('ecole.horaires', [
            'enCours' => $enCours,
            'peutEnvoyer' => $peutProposer && (! $enCours || $element->conflit($enCours, $campus)),
            'comparaison' => $apercu ? $element->comparer((new PageProposal)->forceFill(['shifts' => $apercu]), $campus) : null,
            'mandat' => $actif, 'site' => $campus, 'apercu' => $apercu, 'peutProposer' => $peutProposer,
            'envoi' => $apercu ? $champs['envoi'] : Str::uuid(),
            'historique' => PageProposal::where('campus_id', $site)->latest()->orderByDesc('id')->limit(8)->get(),
        ]);
    }

    public function reagir(Request $request, string $mandat, string $site, string $proposition, TraiterProposition $traiter): RedirectResponse
    {
        $champs = $request->validate(['geste' => 'required|in:repondre,retirer', 'revision' => 'required|integer|min:1', 'message' => 'nullable|string|max:500']);
        $traiter->handle($request->user(), $proposition, $champs['geste'], (int) $champs['revision'], $champs['message'] ?? null, $mandat, $site);

        return redirect()->route('horaires.fiche', [$mandat, $site])->with('status', $champs['geste'] === 'retirer' ? 'Votre demande est retirée.' : 'Réponse enregistrée.');
    }
}
