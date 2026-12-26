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

test('deux textes courts, ou sans rien en commun, ne se marquent pas', function (?string $avant, ?string $apres) {
    expect(MotsChanges::entre($avant, $apres))->toBeNull();
})->with([
    'courts' => ['Le soir', 'Le matin'],
    'tout autre' => ['Bienvenue au centre de formation de la ville', 'Nous accueillons chaque enfant avec soin toute la journée'],
    'rien avant' => [null, 'Bienvenue au centre de formation de la ville'],
    'pareils' => ['Bienvenue au centre de formation', 'Bienvenue au centre de formation'],
]);
