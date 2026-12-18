<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Un tableau PostgreSQL de textes (`text[]`), que PDO rend sous sa forme écrite : `{congo,pointe-noire,"Mongo Mpoukou"}`.
 * Un élément entre guillemets échappe `"` et `\` par une barre oblique inverse. Lecture seule.
 *
 * @implements CastsAttributes<list<string>, never>
 */
final class ListePostgres implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        return self::lire($value, $key);
    }

    /** @return list<string> */
    public static function lire(mixed $valeur, string $colonne): array
    {
        if ($valeur === null || $valeur === '{}') {
            return [];
        }

        if (! is_string($valeur) || ! str_starts_with($valeur, '{') || ! str_ends_with($valeur, '}')) {
            throw new LogicException("La colonne {$colonne} n’est pas un tableau PostgreSQL.");
        }

        return array_map(
            fn (?string $element) => (string) $element,
            str_getcsv(substr($valeur, 1, -1), ',', '"', '\\'),
        );
    }

    /** @param  array<string, mixed>  $attributes */
    public function set(Model $model, string $key, mixed $value, array $attributes): never
    {
        throw new LogicException('Les projections publiques se lisent : elles ne s’écrivent pas depuis Laravel.');
    }
}
