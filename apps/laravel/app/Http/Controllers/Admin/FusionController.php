<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\FusionnerBrouillons;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Deux brouillons pour la même école : choisir ce qui reste, relire, confirmer. Depuis le dossier de la fiche que l'on range. */
final class FusionController extends Controller
{
    private const REGLES = ['motif' => 'required|string|min:3|max:500', 'formulaire' => 'nullable|string|max:40'];

    private const MESSAGES = ['reste.required' => 'Choisis la fiche qui reste.', 'motif.required' => 'Écris pourquoi.', 'motif.min' => 'Écris pourquoi, en quelques mots.'];

    public function fusionner(Request $request, Campus $site, FusionnerBrouillons $action): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier'), 403);
        $champs = $request->validate(['reste' => 'required|uuid', 'preuve' => 'required|string|size:64', 'choix' => 'nullable|array|max:200', 'choix.*' => 'in:reste,range', ...self::REGLES], self::MESSAGES);
        $reste = Campus::query()->with('institution')->find($champs['reste']);
        if ($reste === null) {
            return self::dejaRangee($champs['reste']);
        }
        $choix = $champs['choix'] ?? [];
        $agir = fn () => $action->handle($request->user(), $site->id, $reste->id, $champs['preuve'], $choix, $champs['motif']);
        if ($page = Relecture::demander($request, $agir, fn () => $action->consequence($site->load('institution'), $reste, $choix, $request->user()->voitContactsPrives()))) {
            return $page;
        }
        $agir();

        // Le dossier de la fiche rangée n'existe plus : la suite est chez celle qui reste.
        return to_route('admin.catalogue.site', $reste)->with('status', 'C’est fait. Une seule fiche reste : celle-ci.');
    }

    /** L'une des deux fiches a été rangée depuis un autre onglet : le dire, chez celle qui reste. */
    public static function dejaRangee(string $rangee): RedirectResponse
    {
        $suite = FusionnerBrouillons::suite($rangee);
        abort_if($suite === null, 404);

        return to_route('admin.catalogue.site', $suite)->with('status', 'C’est déjà fait : l’autre fiche a été rangée avec celle-ci. Rien d’autre n’a changé.');
    }

    public function annuler(Request $request, Campus $site, FusionnerBrouillons $action): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier'), 403);
        $champs = $request->validate(['version' => 'required|integer|min:0', ...self::REGLES], self::MESSAGES);
        abort_if($action->retour($site->load('institution')) === null, 409);
        $agir = fn () => $action->annuler($request->user(), $site->id, (int) $champs['version'], $champs['motif']);
        if ($page = Relecture::demander($request, $agir, fn () => $action->consequenceRetour($site))) {
            return $page;
        }
        $agir();
        $place = Place::portee($request);

        return ($place?->dossier === $site->id ? redirect($place->ouverte()) : to_route('admin.catalogue.site', $site))->with('status', 'Fusion annulée. Les deux fiches sont de nouveau séparées.');
    }

    /** La photo d'une fiche pas encore en ligne, pour la comparer. Une photo retirée ne s'ouvre pas. */
    public function photo(Campus $site, string $media): BinaryFileResponse
    {
        $fichier = CampusMedia::query()->visibles()->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))->findOrFail($media)->fichier(true);
        abort_if($fichier === null, 404);

        return response()->file($fichier['chemin'], ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
