<?php

use App\Actions\Recherche\LieuxPublics;
use Dom\HTMLDocument;

/** Douze villes, de la plus fournie à la moins fournie : nom, latitude, longitude. */
const VILLES_DU_DESSIN = [
    ['Brazzaville', -4.27, 15.27], ['Pointe-Noire', -4.78, 11.86], ['Dolisie', -4.20, 12.67], ['Nkayi', -4.18, 13.29],
    ['Ouesso', 1.61, 16.05], ['Impfondo', 1.62, 18.06], ['Owando', -0.48, 15.90], ['Oyo', -1.17, 15.97],
    ['Djambala', -2.54, 14.75], ['Sibiti', -3.69, 13.35], ['Madingou', -4.15, 13.55], ['Kinkala', -4.36, 14.76],
];

/**
 * Les noms et les points tels que la feuille de style les pose, au plus étroit où ils paraissent et au plus large.
 *
 * @return array{noms:array<string,array{float,float,float,float}>,points:array<string,array{float,float,float,float}>}
 */
function boitesDuDessin(string $html, float $largeur, float $police): array
{
    $hauteur = $largeur * 510 / 455;
    $noms = $points = [];
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.point-ville') as $lien) {
        preg_match('/left:([\d.]+)%;top:([\d.]+)%/', (string) $lien->getAttribute('style'), $place);
        [$x, $y] = [$place[1] * $largeur / 100, $place[2] * $hauteur / 100];
        $nom = trim($lien->textContent);
        $l = mb_strlen($nom) * $police * .55 + 12.8;
        $h = $police * 1.5 + 6.4;
        $classes = $lien->classList;
        $gauche = $classes->contains('nom-gauche') ? $x - 16.8 - $l : $x + 16.8;
        $haut = match (true) {
            $classes->contains('nom-haut') => $y - 4.8 - $h,
            $classes->contains('nom-bas') => $y + 4.8,
            default => $y - $h / 2,
        };
        $noms[$nom] = [$gauche, $haut, $gauche + $l, $haut + $h];
        $points[$nom] = [$x - 8, $y - 8, $x + 8, $y + 8];
    }

    return compact('noms', 'points');
}

function seTouchent(array $a, array $b): bool
{
    return $a[0] < $b[2] && $b[0] < $a[2] && $a[1] < $b[3] && $b[1] < $a[3];
}

function dessinDe(int $combien): string
{
    $villes = [];
    foreach (array_slice(VILLES_DU_DESSIN, 0, $combien) as $rang => [$nom, $latitude, $longitude]) {
        $villes[$nom] = ['nom' => $nom, 'lien' => '/ecoles/'.$rang.'/', 'chemin' => (string) $rang,
            'total' => 40 - $rang, 'situes' => 1, 'latitude' => $latitude, 'longitude' => $longitude];
    }

    return view('accueil.dessin', ['points' => app(LieuxPublics::class)->reperes($villes)])->render();
}

it('ne pose aucun nom sur un autre, sur le point d’une autre ville, ni hors du dessin', function (int $combien) {
    $html = dessinDe($combien);
    foreach ([[298.0, 13.6], [448.0, 16.8]] as [$largeur, $police]) {
        ['noms' => $noms, 'points' => $points] = boitesDuDessin($html, $largeur, $police);
        // Les deux villes principales gardent leur nom : c'est le défaut d'origine.
        expect($noms)->toHaveKeys(['Brazzaville', 'Pointe-Noire']);
        foreach ($noms as $nom => $boite) {
            expect($boite[0] >= 0 && $boite[1] >= 0 && $boite[2] <= $largeur && $boite[3] <= $largeur * 510 / 455)
                ->toBeTrue("{$nom} sort du dessin à {$largeur} px");
            foreach ($noms as $autre => $sienne) {
                if ($autre !== $nom) {
                    expect(seTouchent($boite, $sienne))->toBeFalse("{$nom} couvre {$autre} à {$largeur} px");
                    expect(seTouchent($boite, $points[$autre]))->toBeFalse("{$nom} couvre le point de {$autre} à {$largeur} px");
                }
            }
        }
    }
})->with([2, 5, 12]);

it('retire du dessin une ville dont le nom ne tient nulle part', function () {
    $villes = [];
    foreach (['Première', 'Deuxième'] as $nom) {
        $villes[$nom] = ['nom' => $nom, 'lien' => '#', 'chemin' => $nom, 'total' => 1, 'situes' => 1, 'latitude' => -4.0, 'longitude' => 14.0];
    }

    $points = app(LieuxPublics::class)->reperes($villes);

    expect($points)->toHaveCount(1)->and($points[0]['ville']['nom'])->toBe('Première')
        ->and($villes)->toHaveCount(2);
});
