<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\DeplacerSite;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\Institution;
use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Ranger un lieu dans la bonne école, depuis son dossier : lire ce que cela change, puis confirmer. */
final class DeplacementController extends Controller
{
    public function deplacer(Request $request, Campus $site, DeplacerSite $action): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier'), 403);
        $champs = $request->validate(['ecole' => 'required|uuid', ...self::REGLES], self::MESSAGES);
        $arrivee = Institution::query()->findOrFail($champs['ecole']);
        if ($action->dejaDeplace($site, $arrivee, (int) $champs['version'])) {
            $dit = 'Ce lieu a déjà été déplacé : il fait maintenant partie de « '.$site->institution->name.' ». ';
            $dossier = $this->dossier($request, $site);

            return $site->institution_id === $arrivee->id ? $dossier->with('status', $dit.'Rien d’autre n’a changé.')
                : $dossier->withErrors(['demande' => $dit.'Rien de plus n’a été enregistré.']);
        }
        $agir = fn () => $action->handle($request->user(), $site->id, $arrivee->id, (int) $champs['version'], $champs['motif']);
        if ($page = Relecture::demander($request, $agir, fn () => $action->consequence($site->load('institution'), $arrivee))) {
            return $page;
        }
        $agir();

        return $this->dossier($request, $site)->with('status', 'C’est fait. Ce lieu fait maintenant partie de « '.$arrivee->name.' ».');
    }

    public function annuler(Request $request, Campus $site, DeplacerSite $action): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier'), 403);
        $champs = $request->validate(self::REGLES, self::MESSAGES);
        $retour = $action->retour($site->load('institution'));
        abort_if($retour === null, 409);
        $agir = fn () => $action->annuler($request->user(), $site->id, (int) $champs['version'], $champs['motif']);
        if ($page = Relecture::demander($request, $agir, fn () => $action->consequenceRetour($site, $retour['ecole']))) {
            return $page;
        }
        $agir();

        return $this->dossier($request, $site)->with('status', 'Déplacement annulé. Ce lieu est revenu dans « '.$retour['ecole']->name.' ».');
    }

    private const REGLES = ['version' => 'required|integer|min:0', 'motif' => 'required|string|min:3|max:500', 'formulaire' => 'nullable|string|max:40'];

    private const MESSAGES = ['ecole.required' => 'Choisis l’école d’arrivée.', 'motif.required' => 'Écris pourquoi.', 'motif.min' => 'Écris pourquoi, en quelques mots.'];

    /** Le haut du dossier, avec le chemin du retour d'où la personne vient. */
    private function dossier(Request $request, Campus $site): RedirectResponse
    {
        $place = Place::portee($request);

        return $place?->dossier === $site->id ? redirect($place->ouverte()) : to_route('admin.catalogue.site', $site);
    }
}
