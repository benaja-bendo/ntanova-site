<?php

namespace App\Actions\Recherche;

use App\Actions\Ecoles\ReconnaitreEcole;
use App\Models\Campus;
use Illuminate\Database\Eloquent\Builder;

/** Retrouver une école dans l'administration : tous les mots, dans n'importe quel ordre, dans son nom, son lieu ou son numéro. */
final class TrouverEcole
{
    private const NOM = "coalesce((select ecole.name from institutions as ecole where ecole.id = campuses.institution_id),'')";

    private const TEXTE = self::NOM." || ' ' || coalesce(label,'') || ' ' || coalesce(neighbourhood,'') || ' ' || coalesce(district,'') || ' ' || coalesce(city,'') || ' ' || coalesce(public_number::text,'')";

    /** @param  Builder<Campus>  $sites */
    public static function filtrer(Builder $sites, string $recherche): void
    {
        $mots = self::mots($recherche);
        // Une recherche de signes seulement ne trouve rien : elle ne montre pas tout.
        $mots === [] ? $sites->whereRaw('false') : null;
        foreach ($mots as $ecritures) {
            $sites->where(function (Builder $choix) use ($ecritures): void {
                foreach ($ecritures as $mot) {
                    $choix->orWhereRaw("strpos(' ' || ".TexteRecherche::sql(self::TEXTE).', ?) > 0', [' '.$mot]);
                }
            });
        }
    }

    /** De A à Z, sans que les accents déplacent un nom : l'ordre ne bouge pas quand une fiche change.
     * @param  Builder<Campus>  $sites */
    public static function ranger(Builder $sites): void
    {
        $sites->orderByRaw(TexteRecherche::sql(self::NOM))->orderBy('city')->orderBy('id');
    }

    /**
     * Chaque mot, avec la ville qu'il abrège parfois. « École » ou « les » ne servent que seuls ; un pluriel se cherche au singulier.
     *
     * @return list<list<string>>
     */
    private static function mots(string $recherche): array
    {
        $texte = (string) preg_replace('/\b(?:n|no|numero) (?=\d)/', '', TexteRecherche::numero($recherche) ?? TexteRecherche::normaliser($recherche));
        $tous = array_values(array_unique(array_filter(explode(' ', $texte), filled(...))));
        $utiles = array_values(array_diff($tous, ReconnaitreEcole::MOTS_COMMUNS)) ?: $tous;

        return array_map(fn (string $mot): array => [
            strlen($mot) > 3 ? rtrim($mot, 's') : $mot,
            ...array_map(TexteRecherche::normaliser(...), TexteRecherche::VILLES[$mot] ?? []),
        ], $utiles);
    }
}
