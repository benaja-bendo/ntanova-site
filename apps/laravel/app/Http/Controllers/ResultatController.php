<?php

namespace App\Http\Controllers;

use App\Actions\Scolarite\TraiterResultat;
use App\Http\Requests\ResultatRequest;
use Illuminate\Http\RedirectResponse;

class ResultatController extends Controller
{
    public function __invoke(ResultatRequest $request, string $cours, string $inscription, TraiterResultat $action): RedirectResponse
    {
        $action->handle($request->user(), $cours, $inscription, $request->validated());

        return back()->with('status', match ($request->validated('geste')) {
            'saisir' => 'Brouillon enregistré. Les destinataires ne le voient pas.',
            'publier' => 'Résultat communiqué aux seuls destinataires autorisés.',
            'corriger' => 'Correction à valider par une autre personne. La note communiquée reste inchangée.',
            'accepter' => 'Correction validée et communiquée.',
            'refuser' => 'Correction refusée. La note communiquée reste inchangée.',
            default => abort(422),
        });
    }
}
