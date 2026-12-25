<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\NiveauDePage;
use App\Actions\Pages\NoterOui;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Support\Demandes\Place;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Le oui d'une école sans compte à sa page : le noter, ou annuler une erreur. */
final class OuiController extends Controller
{
    public function noter(Request $request, Campus $site, NoterOui $action): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier_sans_compte'), 403);
        $action->noter($request->user(), $site->id, $request->all());

        return $this->dossier($request, $site)->with('status', 'C’est noté. La page dit maintenant « Vérifiée avec l’école ».');
    }

    public function annuler(Request $request, Campus $site, string $oui, NoterOui $action, NiveauDePage $calcul): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier_sans_compte'), 403);
        $champs = $request->validate(['motif' => 'required|string|min:3|max:300'], ['motif.required' => 'Écris pourquoi tu annules ce oui.']);
        $action->annuler($request->user(), $site->id, $oui, $champs['motif']);

        return $this->dossier($request, $site)->with('status', 'Ce oui ne compte plus. La page dit maintenant « '.$calcul->de($site)->niveau->libelle().' ».');
    }

    /** Le haut du dossier : la phrase et la pastille s'y lisent ensemble, et le chemin du retour reste le même. */
    private function dossier(Request $request, Campus $site): RedirectResponse
    {
        $place = Place::portee($request);

        return $place?->dossier === $site->id ? redirect($place->ouverte()) : to_route('admin.catalogue.site', $site);
    }
}
