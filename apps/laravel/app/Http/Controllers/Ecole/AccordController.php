<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ConfirmerFiche;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Http\Requests\DonnerAccordRequest;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AccordController extends Controller
{
    public function index(Request $request, string $mandat, string $site, RubriquePublique $rubrique, AccordDePublication $accord): View
    {
        $choix = SchoolMembership::query()->disponibles($request->user())->findOrFail($mandat);
        $lieu = Campus::query()->visiblesPar($request->user(), $choix, $rubrique->permission())->findOrFail($site);
        $historique = PublicationAgreement::query()->where('campus_id', $site)->where('section', $rubrique)->orderByDesc('edition');

        return view('ecole.accord', ['mandat' => $choix, 'site' => $lieu, 'rubrique' => $rubrique, 'preuve' => $accord->preuve($lieu, $choix, $rubrique),
            'nombre' => max(1, min(60, $request->integer('lignes', 1))),
            'attente' => (clone $historique)->whereIn('status', PublicationAgreement::EN_ATTENTE)->exists(),
            'historique' => $historique->paginate(10)]);
    }

    public function donner(DonnerAccordRequest $request, string $mandat, string $site, RubriquePublique $rubrique, AccordDePublication $accord): RedirectResponse
    {
        $accord->donner($request->user(), $mandat, $site, $rubrique, $request->validated());

        return to_route('accords.index', [$mandat, $site, $rubrique])->with('status', 'Accord daté enregistré. NTanova doit encore vérifier puis publier cette version.');
    }

    public function retirer(Request $request, string $mandat, string $site, RubriquePublique $rubrique, string $id, AccordDePublication $accord): RedirectResponse
    {
        $request->validate(['revision' => 'required|integer|min:1', 'retrait' => 'accepted']);
        $accord->retirer($request->user(), $mandat, $site, $rubrique, $id, $request->integer('revision'));

        return to_route('accords.index', [$mandat, $site, $rubrique])->with('status', 'Accord retiré pour cette version.');
    }

    public function fiche(Request $request, string $mandat, string $site, ConfirmerFiche $confirmation): View|RedirectResponse
    {
        if ($request->isMethod('post')) {
            $champs = $request->validate(['confirmation' => 'accepted', 'preuve' => 'required|string|size:64']);
            $confirmation->handle($request->user(), $mandat, $site, $champs['preuve']);

            return to_route('accords.confirmer', [$mandat, $site])->with('status', 'La direction a confirmé cette version de la fiche.');
        }
        $lieu = Campus::query()->ouvert()->publiques()->findOrFail($site);
        $direction = SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)->covering($lieu)->findOrFail($mandat);

        return view('ecole.confirmation', ['mandat' => $direction, 'site' => $lieu, ...$confirmation->presentation($lieu)]);
    }
}
