<?php

declare(strict_types=1);

use App\Metier\Annuaire\Horaire;

// Même règle que libellesDesHoraires (src/modele/presentation-fiche.ts) : le portage ne doit pas la changer.
it('dit les horaires dans l’ordre de la journée', function (array $horaires, array $libelles) {
    expect(Horaire::libelles($horaires))->toBe($libelles);
})->with([
    'aucun' => [[], []],
    'matin seul' => [[Horaire::Matin], ['Le matin seulement']],
    'après-midi seul' => [[Horaire::ApresMidi], ['L’après-midi seulement']],
    'journée seule' => [[Horaire::Journee], ['Toute la journée']],
    'désordre' => [[Horaire::Soir, Horaire::Matin], ['Le matin', 'Le soir']],
]);
