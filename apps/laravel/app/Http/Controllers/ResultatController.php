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
            $resultat = $action->handle($request->user(), $cours, $inscription, $request->validated());
        } catch (ValidationException $refus) {
            throw $refus->redirectTo(url()->previous().'#eleve-'.$inscription);
        }

        return back()->withFragment('eleve-'.$inscription)->with('eleve', $inscription)->with('sur_place', match ($request->validated('geste')) {
            'saisir' => 'Brouillon enregistré. Les destinataires ne le voient pas.',
            'publier' => 'Note communiquée. '.$resultats->lecteurs(collect([$inscription]))->first(),
            'corriger' => 'Correction à valider par une autre personne. La note communiquée reste inchangée.',
            'effacer' => 'Brouillon effacé. Personne ne l’a reçu.',
            'retirer' => 'Retrait demandé. Un autre professeur de ce cours doit accepter ; d’ici là, la note reste visible.',
            'accepter' => $resultat->withdrawn_at ? 'Note retirée. L’élève et ses parents lisent « Note retirée », sans le chiffre.' : 'Correction validée et communiquée.',
            'refuser' => 'Demande refusée. La note communiquée reste inchangée.',
            default => abort(422),
        });
    }
}
