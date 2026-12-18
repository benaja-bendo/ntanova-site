<?php

namespace App\Http\Controllers\Web;

use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

final class Annuaire
{
    public function __construct(private readonly CataloguePublic $catalogue) {}

    public function index(): View
    {
        return view('annuaire', ['fiches' => $this->catalogue->fiches()]);
    }

    public function lienCourt(string $numero): RedirectResponse
    {
        $fiche = $this->catalogue->parNumero($numero);
        abort_if($fiche === null, 404);

        return new RedirectResponse($fiche->chemin());
    }

    public function fiche(string $slug, string $numero): View
    {
        $fiche = $this->catalogue->parNumero($numero);
        abort_if($fiche === null || $fiche->slug !== $slug, 404);

        $niveaux = [
            'creche' => 'Crèche ou garderie', 'maternelle' => 'Maternelle',
            'primaire' => 'Primaire', 'college' => 'Collège', 'lycee' => 'Lycée',
            'technique' => 'Technique ou professionnel', 'superieur' => 'Supérieur',
            'autre_formation' => 'Autre formation',
        ];
        $moments = array_intersect_key([
            'matin' => 'Le matin', 'apres_midi' => 'L’après-midi',
            'journee' => 'Toute la journée', 'soir' => 'Le soir',
        ], array_flip($fiche->horaires));
        $seul = count($moments) === 1 && (isset($moments['matin']) || isset($moments['apres_midi']));

        return view('fiche', [
            'fiche' => $fiche,
            'niveaux' => array_map(fn (string $code) => $niveaux[$code], $fiche->niveaux),
            'horaires' => implode(' · ', $moments).($seul ? ' seulement' : ''),
        ]);
    }
}
