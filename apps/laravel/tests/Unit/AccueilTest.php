<?php

declare(strict_types=1);

use App\Infrastructure\Fictif\CatalogueFictif;
use App\Metier\Annuaire\Accueil\CarteDeLAccueil;
use App\Metier\Annuaire\Accueil\Compte;
use App\Metier\Annuaire\Accueil\DessinDuCongo;
use App\Metier\Annuaire\Accueil\Jour;
use App\Metier\Annuaire\Accueil\PageAccueil;
use App\Metier\Annuaire\Accueil\VilleDeLAccueil;
use App\Metier\Annuaire\FichePublique;
use App\Routing\PortesVersNtanova;

// L'accueil porté d'Astro (src/pages/index.astro, src/modele/accueil.ts et carte-accueil.ts) : mêmes mots, mêmes nombres.

it('dit les dates et les nombres comme le site Astro', function () {
    expect((new Jour('2026-12-18'))->court())->toBe('18 déc. 2026')
        ->and((new Jour('2026-07-01'))->jourEtMois())->toBe('01/07')
        ->and(Compte::ecoles(1))->toBe('1 école')
        ->and(Compte::ecoles(1234))->toBe("1\u{202F}234 écoles")
        ->and(Compte::voirLesEcoles(0))->toBe('Voir la liste')
        ->and(Compte::voirLesEcoles(1))->toBe('Voir l’école')
        ->and(Compte::voirLesEcoles(9))->toBe('Voir les 9 écoles');
});

it('refuse un jour mal écrit', function () {
    new Jour('18/12/2026');
})->throws(InvalidArgumentException::class);

it('tire niveaux, profils et villes du catalogue, sans rien inventer', function () {
    $accueil = new PageAccueil((new CatalogueFictif)->fiches());

    expect($accueil->total())->toBe(2)
        ->and($accueil->voirLesEcoles())->toBe('Voir les 2 écoles')
        ->and(array_map(fn ($niveau) => $niveau->lettre, $accueil->niveaux()))->toBe(['M', 'P', 'C', 'L'])
        // Aucun profil à zéro école : « Au lycée, ou j’ai le bac » disparaît sans supérieur.
        ->and(array_map(fn ($profil) => [$profil->valeur, $profil->compte()], $accueil->profils()))->toBe([
            ['M,P', '2 écoles'], ['C', '1 école'], ['L', '1 école'], ['soir', '1 école'],
        ]);

    [$ville] = $accueil->villes();
    expect($ville->nom)->toBe('Pointe-Noire')
        ->and($ville->compte())->toBe('2 écoles')
        ->and($ville->dessin())->toBe('ville-pointe-noire')
        ->and($ville->arrondissementsCites())->toBe('Loandjili, Mongo-Mpoukou');
});

it('dessine la carte exactement comme carteDeLAccueil, étiquettes comprises', function () {
    // Le jeu et les valeurs attendues viennent de la fonction TypeScript, rejouée le 18/12/2026 sur ces positions.
    $jeu = [
        ['Pointe-Noire', 'pointe-noire', [[-4.7955, 11.928], [-4.8, 11.89], [-4.815, 11.94], [-4.7812, 11.8652], [null, null], [-4.79, 11.93], [-4.791, 11.925]]],
        ['Brazzaville', 'brazzaville', [[-4.2634, 15.2429], [-4.25, 15.28]]],
        ['Dolisie', 'dolisie', [[-4.1983, 12.6666]]],
        ['Ouesso', 'ouesso', [[1.6136, 16.0517]]],
        ['Hors champ', 'hors', [[6.0, 20.0]]],
    ];
    $villes = [];
    $fiches = [];
    foreach ($jeu as [$nom, $slug, $positions]) {
        $villes[] = new VilleDeLAccueil($nom, $slug, count($positions), []);
        foreach ($positions as [$latitude, $longitude]) {
            $fiches[] = new FichePublique((string) (100000 + count($fiches)), 'f', 'F', 'Site', $nom, $slug, 'A', 'a', [], [], $latitude, $longitude, []);
        }
    }

    $carte = DessinDuCongo::depuis($villes, $fiches);
    $nombre = CarteDeLAccueil::nombre(...);

    expect(array_map($nombre, $carte->boite))->toBe(['-36', '-36', '527.3000000000001', '594'])
        ->and($nombre($carte->pas))->toBe('9.3')
        ->and(array_map(fn ($point) => [$nombre($point->x), $nombre($point->y), $nombre($point->r)], $carte->points))->toBe([
            ['297', '129.9', '3.5'], ['102.1', '464', '3.5'], ['250.6', '464', '4.3'], ['55.7', '501.1', '5.3'],
        ])
        // Dolisie n'a pas de place libre : son point reste, son étiquette non ; « Hors champ » n'allume rien.
        ->and(array_map(fn ($ville) => [$ville->nom, $nombre($ville->gauche), $nombre($ville->haut), $ville->place], $carte->villes))->toBe([
            ['Pointe-Noire', '17.4', '90', 'droite-milieu'],
            ['Brazzaville', '54.3', '84.7', 'gauche-haut'],
            ['Ouesso', '62.9', '27.4', 'gauche-milieu'],
        ]);
});

it('ouvre les portes comme le site Astro : formulaire, sinon WhatsApp, sinon rien', function () {
    $fermes = new PortesVersNtanova('+242 00 000 00 00', formulairesOuverts: false);
    $ouverts = new PortesVersNtanova('', formulairesOuverts: true);

    expect($fermes->whatsApp('Bonjour NTanova, une école manque : '))
        ->toBe('https://wa.me/242000000000?text=Bonjour%20NTanova%2C%20une%20%C3%A9cole%20manque%20%3A%20')
        ->and($fermes->annuaire('manque', 'accueil', '/repli/'))->toBe('/repli/')
        ->and($ouverts->annuaire('manque', 'accueil', null))->toBe('/contribuer/?type=manque&depuis=accueil')
        ->and($ouverts->whatsApp())->toBeNull()
        ->and((new PortesVersNtanova('0123', false))->whatsApp())->toBeNull()
        ->and($fermes->contact('pied'))->toBe('/contact/?depuis=pied');
});
