<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Metier\Annuaire\Accueil\Jour;
use App\Metier\Annuaire\Accueil\PageAccueil;
use App\Metier\Annuaire\CataloguePublic;
use App\Routing\PortesVersNtanova;
use Illuminate\Contracts\View\View;

/** L'accueil (src/pages/index.astro) : les nombres, villes et niveaux viennent du catalogue publié. */
final class AccueilController extends Controller
{
    public function __invoke(CataloguePublic $catalogue, PortesVersNtanova $portes): View
    {
        $accueil = new PageAccueil($catalogue->fiches());
        $site = rtrim(config()->string('ntanova.site'), '/').'/';

        return view('accueil.index', [
            'accueil' => $accueil,
            'niveaux' => $accueil->niveaux(),
            'profils' => $accueil->profils(),
            'villes' => $accueil->villes(),
            'carte' => $accueil->carte(),
            'jour' => new Jour(now('Africa/Brazzaville')->toDateString()),
            // L'exemple de la bande des mentions : ses dates sont celles de la démonstration.
            'exempleVuLe' => new Jour('2026-11-12'),
            'exempleConfirmeLe' => new Jour('2026-11-18'),
            'manque' => $portes->annuaire('manque', 'accueil', $portes->whatsApp('Bonjour NTanova, une école manque : ')),
            // Le moteur de recherche du site, pour les moteurs : la recherche « Quoi ? » de « Les écoles ».
            'donnees' => [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                'name' => 'NTanova',
                'url' => $site,
                'inLanguage' => 'fr',
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => $site.'ecoles/?q={q}',
                    'query-input' => 'required name=q',
                ],
            ],
        ]);
    }
}
