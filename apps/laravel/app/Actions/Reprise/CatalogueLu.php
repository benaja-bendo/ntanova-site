<?php

namespace App\Actions\Reprise;

/** Données contrôlées avant le premier rattachement de compte. */
final class CatalogueLu
{
    public const FAMILLES = [
        'education_domains' => 'domaines',
        'campus_cycles' => 'cycles',
        'campus_programs' => 'formations',
        'campus_fees' => 'frais',
        'campus_media' => 'medias',
    ];

    /** @param  array<string,mixed>|null  $site */
    public static function publie(?array $site): bool
    {
        return $site !== null && $site['publication'] === 'publiee'
            && $site['deleted_at'] === null && $site['public_number'] !== null;
    }

    /** @param array<string, array<string, mixed>> $divisions
     * @param  array<string, array<string, mixed>>  $etablissements
     * @param  array<string, array<string, mixed>>  $sites
     * @param  list<int>  $numeros
     * @param  list<array<string, mixed>>  $adresses
     * @param  list<array<string, mixed>>  $ecarts
     * @param  array<string,list<array<string,mixed>>>  $tables
     */
    public function __construct(
        public readonly array $divisions,
        public readonly array $etablissements,
        public readonly array $sites,
        public readonly array $numeros,
        public readonly array $adresses,
        public readonly array $ecarts,
        public readonly array $tables,
    ) {}
}
