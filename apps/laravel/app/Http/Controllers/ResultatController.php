<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\ResultatsDuCours;
use App\Actions\Scolarite\TraiterResultat;
use App\Http\Requests\ResultatRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

class ResultatController extends Controller
{
    public function __invoke(ResultatRequest $request, string $cours, string $inscription, TraiterResultat $action, ResultatsDuCours $resultats): RedirectResponse
    {
        try {
            $action->handle($request->user(), $cours, $inscription, $request->validated());
        } catch (ValidationException $refus) {
            throw $refus->redirectTo(url()->previous().'#eleve-'.$inscription);
        }

        return back()->withFragment('eleve-'.$inscription)->with('eleve', $inscription)->with('sur_place', match ($request->validated('geste')) {
            'saisir' => 'Brouillon enregistré. Les destinataires ne le voient pas.',
            'publier' => 'Note communiquée. '.$resultats->lecteurs(collect([$inscription]))->first(),
            'corriger' => 'Correction à valider par une autre personne. La note communiquée reste inchangée.',
            'accepter' => 'Correction validée et communiquée.',
            'refuser' => 'Correction refusée. La note communiquée reste inchangée.',
            default => abort(422),
        });
    }
}
