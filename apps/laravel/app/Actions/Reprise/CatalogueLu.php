<?php

namespace App\Actions\Reprise;

/** Données contrôlées avant le premier rattachement de compte. */
final class CatalogueLu
{
    /** @param array<string, array<string, mixed>> $divisions
     * @param  array<string, array<string, mixed>>  $etablissements
     * @param  array<string, array<string, mixed>>  $sites
     * @param  list<int>  $numeros
     * @param  list<array<string, mixed>>  $adresses
     * @param  list<array<string, mixed>>  $ecarts
     */
    public function __construct(
        public readonly array $divisions,
        public readonly array $etablissements,
        public readonly array $sites,
        public readonly array $numeros,
        public readonly array $adresses,
        public readonly array $ecarts,
    ) {}
}
