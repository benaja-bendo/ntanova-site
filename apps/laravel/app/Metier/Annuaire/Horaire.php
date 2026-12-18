<?php

declare(strict_types=1);

namespace App\Metier\Annuaire;

/** Les moments de cours d'un campus, dans l'ordre de la journée (study_shift dans src/modele/listes.ts). */
enum Horaire: string
{
    case Matin = 'matin';
    case ApresMidi = 'apres_midi';
    case Journee = 'journee';
    case Soir = 'soir';

    public function libelle(): string
    {
        return match ($this) {
            self::Matin => 'Le matin',
            self::ApresMidi => 'L’après-midi',
            self::Journee => 'Toute la journée',
            self::Soir => 'Le soir',
        };
    }

    /**
     * Les libellés dans l'ordre de la journée. Un seul moment, le matin ou l'après-midi, se dit « seulement » : la question
     * d'une famille de maternelle est « mi-temps ou plein temps ? » (libellesDesHoraires dans src/modele/presentation-fiche.ts).
     *
     * @param  list<self>  $horaires
     * @return list<string>
     */
    public static function libelles(array $horaires): array
    {
        $dansLOrdre = array_values(array_filter(self::cases(), fn (self $horaire) => in_array($horaire, $horaires, true)));

        if (count($dansLOrdre) === 1 && in_array($dansLOrdre[0], [self::Matin, self::ApresMidi], true)) {
            return [$dansLOrdre[0]->libelle().' seulement'];
        }

        return array_map(fn (self $horaire) => $horaire->libelle(), $dansLOrdre);
    }
}
