<?php

use App\Support\Demandes\MotsChanges;

$enClair = fn (array $morceaux): string => implode('', array_map(fn (array $m): string => $m[1] ? '['.$m[0].']' : $m[0], $morceaux));

test('un texte long montre les mots qui changent, et reste lisible en entier', function () use ($enClair) {
    $avant = 'Bienvenue au centre. Nos cours ont lieu le soir, et un essai est possible.';
    $apres = 'Bienvenue au centre. Nos cours ont lieu le matin et le soir, et un essai gratuit est possible.';
    [$gauche, $droite] = MotsChanges::entre($avant, $apres);
    expect(implode('', array_column($gauche, 0)))->toBe($avant)->and(implode('', array_column($droite, 0)))->toBe($apres)
        ->and($enClair($gauche))->toBe($avant)
        ->and($enClair($droite))->toStartWith('Bienvenue au centre. Nos cours ont lieu le [')->toContain('matin')->toEndWith('et un essai [gratuit] est possible.');
});

test('un mot remplacé se marque des deux côtés, sans perdre les retours à la ligne', function () use ($enClair) {
    [$gauche, $droite] = MotsChanges::entre("Nos cours\nont lieu le soir au centre.", "Nos cours\nont lieu le matin au centre.");
    expect($enClair($gauche))->toBe("Nos cours\nont lieu le [soir] au centre.")->and($enClair($droite))->toBe("Nos cours\nont lieu le [matin] au centre.");
});

test('la ponctuation qui suit un mot se compare à part', function (string $avant, string $apres, string $gauche, string $droite) use ($enClair) {
    $morceaux = MotsChanges::entre($avant, $apres);
    expect(implode('', array_column($morceaux[0], 0)))->toBe($avant)->and(implode('', array_column($morceaux[1], 0)))->toBe($apres)
        ->and($enClair($morceaux[0]))->toBe($gauche)->and($enClair($morceaux[1]))->toBe($droite);
})->with([
    'le mot garde sa place quand la fin de la phrase s’en va' => [
        'Pour les personnes qui travaillent la journée. Passez nous voir.', 'Pour les personnes qui travaillent. Passez nous voir.',
        'Pour les personnes qui travaillent [la journée]. Passez nous voir.', 'Pour les personnes qui travaillent. Passez nous voir.',
    ],
    'une virgule ajoutée' => [
        'Venez à l’école le matin ou le soir.', 'Venez à l’école le matin, ou le soir.',
        'Venez à l’école le matin ou le soir.', 'Venez à l’école le matin[,] ou le soir.',
    ],
    'une espace insécable avant le signe' => [
        "Bienvenue dans notre centre, un essai est possible\u{A0}!", 'Bienvenue dans notre centre, un essai est possible.',
        "Bienvenue dans notre centre, un essai est possible\u{A0}[!]", 'Bienvenue dans notre centre, un essai est possible[.]',
    ],
    'les nombres, les heures et les élisions restent entiers' => [
        "L’inscription à l’école coûte 25\u{202F}000 francs, dès 7\u{A0}h\u{A0}30, soit 3,5 heures.", "L’inscription à l’école coûte 25\u{202F}000 francs, dès 7\u{A0}h\u{A0}30, soit 4,5 heures.",
        "L’inscription à l’école coûte 25\u{202F}000 francs, dès 7\u{A0}h\u{A0}30, soit [3,5] heures.", "L’inscription à l’école coûte 25\u{202F}000 francs, dès 7\u{A0}h\u{A0}30, soit [4,5] heures.",
    ],
]);

test('la ponctuation ne rend pas deux textes plus longs ni plus proches', function (string $avant, string $apres) {
    expect(MotsChanges::entre($avant, $apres))->toBeNull();
})->with([
    'cinq mots et trois signes' => ['Le soir, le samedi, ici.', 'Le soir, le dimanche, ici.'],
    'seuls les signes se ressemblent' => ['Anglais, lingala, français, kituba, chinois, portugais.', 'Danse, musique, théâtre, dessin, couture, cuisine.'],
    'seules les espaces changent' => ['Un essai est possible au centre', "Un essai est possible au\u{A0}centre"],
]);

test('deux textes courts, ou sans rien en commun, ne se marquent pas', function (?string $avant, ?string $apres) {
    expect(MotsChanges::entre($avant, $apres))->toBeNull();
})->with([
    'courts' => ['Le soir', 'Le matin'],
    'tout autre' => ['Bienvenue au centre de formation de la ville', 'Nous accueillons chaque enfant avec soin toute la journée'],
    'rien avant' => [null, 'Bienvenue au centre de formation de la ville'],
    'pareils' => ['Bienvenue au centre de formation', 'Bienvenue au centre de formation'],
]);
