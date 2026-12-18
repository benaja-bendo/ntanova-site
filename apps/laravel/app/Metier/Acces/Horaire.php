<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Le moment des cours d'un site (`public.study_shift`), dans l'ordre de la journée, avec les mots d'Astro (`libelleHoraire`). */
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
     * Les valeurs connues, dans l'ordre de la journée (la base les rend dans l'ordre alphabétique) ; une valeur inconnue est tue.
     *
     * @return list<self>
     */
    public static function dansLOrdre(mixed $valeurs): array
    {
        $valeurs = is_array($valeurs) ? $valeurs : [];

        return array_values(array_filter(self::cases(), fn (self $h) => in_array($h->value, $valeurs, true)));
    }

    /** @param  list<self>  $horaires */
    public static function enClair(array $horaires): string
    {
        return $horaires === [] ? 'Non renseignés' : implode(', ', array_map(fn (self $h) => $h->libelle(), $horaires));
    }
}
