<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Annuaire\CataloguePublic;
use App\Metier\Annuaire\FichePublique;
use App\Metier\Annuaire\Horaire;
use App\Metier\Annuaire\Niveau;
use App\Metier\Annuaire\Rythme;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Le catalogue public lu dans PostgreSQL, avec le rôle de lecture de Laravel : les campus et leurs établissements par
 * Eloquent, les niveaux et les rythmes par le constructeur de requêtes (projections `public_campus_cycles` et
 * `public_campus_programs`, sans modèle à ce lot). Quatre requêtes au plus, quel que soit le nombre de fiches.
 * Les règles de lecture sont celles de l'adaptateur Astro (`src/infra/supabase/catalogue.ts`).
 */
final class CataloguePostgres implements CataloguePublic
{
    public function parNumero(string $numero): ?FichePublique
    {
        // Six chiffres, comme le tire la base (`campuses_public_number_check`) : rien d'autre n'atteint PostgreSQL.
        if (preg_match('/^[1-9]\d{5}$/', $numero) !== 1) {
            return null;
        }

        return $this->lire(Campus::query()->where('public_number', (int) $numero))[0] ?? null;
    }

    public function fiches(): array
    {
        return $this->lire(Campus::query()->orderBy('id'));
    }

    /**
     * @param  Builder<Campus>  $requete
     * @return list<FichePublique>
     */
    private function lire(Builder $requete): array
    {
        /** @var Collection<int, Campus> $campus */
        $campus = $requete->with('etablissement')->get();
        if ($campus->isEmpty()) {
            return [];
        }

        $ids = array_values($campus->map(fn (Campus $c): string => $c->id)->all());
        $niveaux = $this->parCampus('public_campus_cycles', 'cycle', $ids);
        $rythmes = $this->parCampus('public_campus_programs', 'rhythms', $ids);

        return array_values($campus->map(fn (Campus $c) => new FichePublique(
            numero: (string) $c->public_number,
            slug: $c->slug,
            nom: $c->etablissement->institution_name,
            etiquette: $c->label ?? '',
            // Les adresses suivent les niveaux de geo_divisions : 0 pays, 1 département, 2 ville, 3 arrondissement.
            ville: $c->division_names[2] ?? '',
            villeSlug: $c->division_slugs[2] ?? '',
            arrondissement: $c->division_names[3] ?? $c->division_names[2] ?? '',
            arrondissementSlug: $c->division_slugs[3] ?? $c->division_slugs[2] ?? '',
            niveaux: self::dansLOrdre(Niveau::cases(), $niveaux[$c->id] ?? []),
            horaires: self::dansLOrdre(Horaire::cases(), $c->shifts),
            latitude: $c->latitude,
            longitude: $c->longitude,
            rythmes: self::dansLOrdre(Rythme::cases(), $rythmes[$c->id] ?? []),
        ))->all());
    }

    /**
     * Les valeurs d'une projection, rangées par campus, en une requête.
     *
     * @param  list<string>  $ids
     * @return array<string, list<string>>
     */
    private function parCampus(string $vue, string $colonne, array $ids): array
    {
        $valeurs = [];
        foreach (DB::connection('annuaire')->table($vue)->select(['campus_id', $colonne])->whereIn('campus_id', $ids)->get() as $ligne) {
            /** @var object{campus_id: string} $ligne */
            $brut = $ligne->{$colonne} ?? null;
            $elements = is_string($brut) && str_starts_with($brut, '{') ? ListePostgres::lire($brut, $colonne) : [(string) $brut];
            $valeurs[$ligne->campus_id] = [...($valeurs[$ligne->campus_id] ?? []), ...$elements];
        }

        return $valeurs;
    }

    /**
     * Les valeurs connues d'une liste fermée, une fois chacune, dans l'ordre de ses cas ; une valeur inconnue est ignorée,
     * comme `niveauxConnus` côté Astro.
     *
     * @template T of \BackedEnum
     *
     * @param  list<T>  $cas
     * @param  list<string>  $valeurs
     * @return list<T>
     */
    private static function dansLOrdre(array $cas, array $valeurs): array
    {
        return array_values(array_filter($cas, fn (\BackedEnum $un) => in_array($un->value, $valeurs, true)));
    }
}
