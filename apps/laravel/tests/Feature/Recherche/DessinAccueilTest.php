<?php

use App\Actions\Recherche\LieuxPublics;
use App\Actions\Recherche\PlacerLesNoms;
use Dom\Element;
use Dom\HTMLDocument;

/** Douze villes, de la plus fournie à la moins fournie : nom, latitude, longitude. */
const VILLES_DU_DESSIN = [
    ['Brazzaville', -4.27, 15.27], ['Pointe-Noire', -4.78, 11.86], ['Dolisie', -4.20, 12.67], ['Nkayi', -4.18, 13.29],
    ['Ouesso', 1.61, 16.05], ['Impfondo', 1.62, 18.06], ['Owando', -0.48, 15.90], ['Oyo', -1.17, 15.97],
    ['Djambala', -2.54, 14.75], ['Sibiti', -3.69, 13.35], ['Madingou', -4.15, 13.55], ['Kinkala', -4.36, 14.76],
];

/** Les villes publiées fin 2026 : quatre d’entre elles ont leur point à quelques unités d’une voisine. */
const VILLES_SERREES = [
    ['Pointe-Noire', -4.78, 11.86], ['Brazzaville', -4.27, 15.27], ['Kintélé', -4.14, 15.34], ['Hinda', -4.63, 12.06],
    ['Nkayi', -4.18, 13.29], ['Ouesso', 1.61, 16.05], ['Owando', -0.48, 15.90], ['Oyo', -1.17, 15.97],
];

/** @param  list<array{string,float,float}>  $liste */
function dessinDe(array $liste): string
{
    $villes = [];
    foreach ($liste as $rang => [$nom, $latitude, $longitude]) {
        $villes[$nom] = ['nom' => $nom, 'cle' => $nom, 'lien' => '/ecoles/'.$rang.'/', 'chemin' => (string) $rang,
            'total' => 40 - $rang, 'situes' => 1, 'latitude' => $latitude, 'longitude' => $longitude];
    }

    return view('accueil.dessin', ['points' => app(LieuxPublics::class)->reperes($villes)])->render();
}

/**
 * Ce que le dessin pose pour chaque ville, dans les unités de son viewBox : le cartouche, le point et le trait.
 *
 * @return array<string,array{cartouche:array{float,float,float,float},point:array{float,float,float,float},trait:array{array{float,float},array{float,float}}}>
 */
function posesDuDessin(string $html): array
{
    $poses = [];
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.point-ville') as $lien) {
        $lu = fn (Element $element, string $attribut): float => (float) $element->getAttribute($attribut);
        [$rect, $point, $trait] = [$lien->querySelector('rect'), $lien->querySelector('.pastille'), $lien->querySelector('line')];
        $poses[trim($lien->querySelector('text')->textContent)] = [
            'cartouche' => [$lu($rect, 'x'), $lu($rect, 'y'), $lu($rect, 'x') + $lu($rect, 'width'), $lu($rect, 'y') + $lu($rect, 'height')],
            'point' => [$lu($point, 'cx') - 8, $lu($point, 'cy') - 8, $lu($point, 'cx') + 8, $lu($point, 'cy') + 8],
            'trait' => [[$lu($trait, 'x1'), $lu($trait, 'y1')], [$lu($trait, 'x2'), $lu($trait, 'y2')]],
        ];
    }

    return $poses;
}

function seTouchent(array $a, array $b): bool
{
    return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
}

/** Le trait, échantillonné finement, entre-t-il dans la boîte ? Une autre méthode que celle du code vérifié. */
function traitDans(array $trait, array $boite): bool
{
    [[$x1, $y1], [$x2, $y2]] = $trait;
    for ($t = 0; $t <= 1; $t += .005) {
        [$x, $y] = [$x1 + ($x2 - $x1) * $t, $y1 + ($y2 - $y1) * $t];
        if ($x > $boite[0] && $x < $boite[2] && $y > $boite[1] && $y < $boite[3]) {
            return true;
        }
    }

    return false;
}

function verifierLeDessin(array $poses): void
{
    [$gauche, $haut, $largeur, $hauteur] = PlacerLesNoms::VUE;
    foreach ($poses as $nom => ['cartouche' => $boite, 'trait' => $trait]) {
        expect($boite[0] >= $gauche && $boite[1] >= $haut && $boite[2] <= $gauche + $largeur && $boite[3] <= $haut + $hauteur)
            ->toBeTrue("{$nom} sort du dessin");
        foreach ($poses as $autre => $sienne) {
            if ($autre !== $nom) {
                expect(seTouchent($boite, $sienne['cartouche']))->toBeFalse("{$nom} couvre {$autre}");
                expect(seTouchent($boite, $sienne['point']))->toBeFalse("{$nom} couvre le point de {$autre}");
                expect(traitDans($trait, $sienne['cartouche']))->toBeFalse("le trait de {$nom} passe sur {$autre}");
            }
        }
    }
}

it('ne pose aucun nom sur un autre, sur le point d’une autre ville, ni hors du dessin', function (int $combien) {
    $poses = posesDuDessin(dessinDe(array_slice(VILLES_DU_DESSIN, 0, $combien)));
    // Les deux villes principales gardent leur nom : c'est le défaut d'origine.
    expect($poses)->toHaveKeys(['Brazzaville', 'Pointe-Noire']);
    verifierLeDessin($poses);
})->with([2, 5, 12]);

it('nomme les huit villes publiées, même quand leurs points se touchent', function () {
    $poses = posesDuDessin(dessinDe(VILLES_SERREES));
    expect(array_keys($poses))->toBe(array_column(VILLES_SERREES, 0));
    verifierLeDessin($poses);
});

it('retire du dessin une ville dont le nom ne tient nulle part, au-delà de huit', function () {
    $amas = array_map(fn (int $i) => ['Ville au nom très long '.$i, -4.0, 14.0], range(1, 40));
    $poses = posesDuDessin(dessinDe($amas));
    expect(count($poses))->toBeGreaterThan(0)->toBeLessThanOrEqual(8);
    verifierLeDessin($poses);
});
