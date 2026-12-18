<?php

declare(strict_types=1);

namespace App\View\Composers;

use App\Metier\Annuaire\Accueil\Jour;
use App\Routing\PagesAstro;
use App\Routing\PortesVersNtanova;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Ce que le gabarit public (PagePublique.astro) calcule pour chaque page : l'adresse canonique, l'entrée allumée du menu,
 * les portes du pied et le jour de l'annuaire.
 */
final readonly class GabaritPublic
{
    /** La couleur de la barre du navigateur sur Android : le jeton --fond-entete (vérifié contre src/ui/jetons.css). */
    public const string COULEUR_DE_LA_BARRE = '#084337';

    public function __construct(
        private Request $requete,
        private PortesVersNtanova $portes,
    ) {}

    public function compose(View $vue): void
    {
        $chemin = '/'.ltrim($this->requete->getPathInfo(), '/');

        $vue->with([
            'canonique' => rtrim(config()->string('ntanova.site'), '/').$chemin,
            'couleurDeLaBarre' => self::COULEUR_DE_LA_BARRE,
            // « Trouver une école », c'est l'accueil, la liste, les lieux et les fiches : il reste allumé sur l'accueil.
            'entrees' => [
                ['href' => route('ecoles.index', absolute: false), 'texte' => 'Trouver une école', 'courant' => $chemin === '/' || str_starts_with($chemin, '/ecoles')],
                ['href' => PagesAstro::ORIENTER, 'texte' => 'S’orienter', 'courant' => str_starts_with($chemin, '/orienter')],
                ['href' => PagesAstro::POUR_LES_ECOLES, 'texte' => 'Pour les écoles', 'courant' => str_starts_with($chemin, '/pour-les-ecoles')],
            ],
            'espaceEcoleOuvert' => config()->boolean('ntanova.espace_ecole_ouvert'),
            'signaler' => $this->portes->annuaire('erreur', 'pied', $this->portes->whatsApp('Bonjour NTanova, une erreur sur une fiche : ')),
            'ecrire' => $this->portes->contact('pied'),
            'ajouter' => $this->portes->annuaire('manque', 'pied', PagesAstro::REFERENCER),
            'misAJourLe' => (new Jour(now('Africa/Brazzaville')->toDateString()))->court(),
        ]);
    }
}
