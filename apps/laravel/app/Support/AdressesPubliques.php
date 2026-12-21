<?php

namespace App\Support;

use Illuminate\Support\Arr;

final class AdressesPubliques
{
    /** L’origine configurée garde la canonique indépendante de l’en-tête Host. */
    public static function absolue(string $chemin): string
    {
        return rtrim(config('app.url'), '/').'/'.ltrim($chemin, '/');
    }

    /** @param array<string,mixed> $choix */
    public static function annuaire(array $choix = []): string
    {
        $parametres = Arr::query(array_filter($choix, static fn ($v) => $v !== '' && $v !== null && $v !== []));

        return route('annuaire').'/'.($parametres === '' ? '' : '?'.$parametres);
    }

    public static function indexable(): bool
    {
        return config('annuaire.indexable') && ! config('espaces.simulation');
    }
}
