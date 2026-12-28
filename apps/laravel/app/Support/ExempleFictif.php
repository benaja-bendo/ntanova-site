<?php

namespace App\Support;

use App\Actions\Pages\FraisPublics;

/**
 * L’école inventée qui sert d’exemple : une seule source pour « Pour les écoles » et la fiche d’exemple.
 * Elle n’existe pas en base : elle ne peut paraître ni dans l’annuaire ni sur la carte.
 */
final class ExempleFictif
{
    public const NON_INDIQUE = 'Pas encore indiqué';

    /** @return array{nom:string,lieu:string,niveaux:string,statut:string,repere:string,releve:string,horaires:list<array{classes:string,heures:string}>,frais:list<array{annee:string,accord:string,lignes:list<array<string,mixed>>}>} */
    public static function ecole(): array
    {
        $classe = fn (string $intitule, int $montant, string $inscription): array => [
            'intitule' => $intitule, 'scolarite' => FraisPublics::argent($montant).' par mois', 'mois' => '9 mois facturés',
            'annexes' => ['Inscription' => $inscription], 'conditions' => null,
        ];

        return [
            'nom' => 'École Les Manguiers',
            'lieu' => 'Quartier imaginaire',
            'niveaux' => 'Primaire et collège',
            'statut' => 'Établissement privé',
            'repere' => 'Un portail vert à côté du marché, en face du terrain de sport.',
            'releve' => '2026-11-18',
            'horaires' => [
                ['classes' => 'CP1 à CM2', 'heures' => 'Du lundi au vendredi, de 7 h 30 à 12 h 30'],
                ['classes' => '6e à 3e', 'heures' => 'Du lundi au vendredi, de 13 h à 17 h 30'],
            ],
            'frais' => [[
                'annee' => '2026-2027',
                'accord' => '2026-11-12',
                'lignes' => [
                    $classe('CP1', 9000, self::NON_INDIQUE),
                    $classe('6e', 12000, FraisPublics::argent(15000)),
                ],
            ]],
        ];
    }
}
