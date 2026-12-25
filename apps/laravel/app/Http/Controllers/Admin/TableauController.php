<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Pilotage\ListesDuCatalogue;
use App\Actions\Pilotage\OuvrirDemande;
use App\Actions\Pilotage\ReponsesDesEcoles;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RetourATraiter;
use App\Support\Demandes\LigneATraiter;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TableauController extends Controller
{
    /**
     * La demande ouverte vit dans l'adresse. « demande » est choisie : le téléphone la montre seule. « suite » vient d'une décision :
     * l'ordinateur l'ouvre à côté de la liste, le téléphone reprend la liste à cet endroit.
     */
    public function __invoke(Request $request, DemandesATraiter $demandes, OuvrirDemande $ouvrir, ReponsesDesEcoles $reponses, ListesDuCatalogue $listes): View
    {
        $champs = $request->validate([
            'filtre' => ['nullable', Rule::in(array_keys(DemandesATraiter::FILTRES))], 'page' => 'nullable|integer|min:1',
            'demande' => ['nullable', 'string', 'regex:'.DemandesATraiter::CLE], 'suite' => ['nullable', 'string', 'regex:'.DemandesATraiter::CLE],
        ]);
        RetourATraiter::affichee($request);
        $acteur = $request->user();
        $gestes = $acteur->gestesInternes();
        $filtre = $champs['filtre'] ?? null;
        $file = $demandes->lire($acteur, $gestes, $filtre, (int) ($champs['page'] ?? 1));
        $lignes = $file['lignes']->getCollection();
        $trouver = fn (?string $cle): ?LigneATraiter => $cle === null ? null : $lignes->firstWhere('cle', $cle) ?? $demandes->trouver($acteur, $gestes, $cle);

        $choisie = $trouver($champs['demande'] ?? null);
        $ouverte = $choisie ?? $lignes->firstWhere('cle', $champs['suite'] ?? null) ?? $lignes->first();
        $place = ['filtre' => $filtre, 'page' => $file['lignes']->currentPage() > 1 ? $file['lignes']->currentPage() : null];
        $catalogue = in_array('decider', $gestes, true);
        $suite = $ouverte === null ? null : $demandes->voisine($acteur, $gestes, $filtre, $ouverte->cle);

        return view('admin', $file + [
            'filtre' => $filtre,
            'place' => array_filter($place),
            'choisie' => $choisie !== null,
            'reprise' => isset($champs['suite']),
            // Une décision vient de le dire, ou une erreur : pas une phrase de plus.
            'dejaTraitee' => isset($champs['demande']) && $choisie === null && ! $request->session()->has('errors') && ! $request->session()->has('status'),
            'ouverte' => $ouverte,
            'demande' => $ouverte === null ? null : $ouvrir->handle($ouverte, $acteur, $gestes, $place + ['suite' => $suite]),
            'dossier' => $catalogue && $ouverte?->siteId ? Place::lire($place + ['demande' => $ouverte->cle, 'suite' => $suite])->sur(route('admin.catalogue.site', $ouverte->siteId)) : null,
            'catalogue' => $catalogue,
            'reperes' => $catalogue ? $listes->reperes() : null,
            'ecoles' => array_intersect(['relire', 'publier'], $gestes) !== [] ? $reponses->lire($catalogue) : null,
        ]);
    }
}
