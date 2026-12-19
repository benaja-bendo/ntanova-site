<?php

namespace App\Actions\Reprise;

/**
 * Ce que l'analyse de la source a décidé de reprendre. Les comptes ne sont gardés que par identifiant ;
 * leur contenu est relu par lots au moment d'écrire. Établissements, sites et mandats, peu nombreux,
 * sont gardés en lignes prêtes à écrire.
 */
class PlanDeReprise
{
    /**
     * @param  array<string, true>  $comptes  Identifiants des comptes repris.
     * @param  array<string, true>  $relaisActifs  Comptes repris qui reçoivent le rôle « relais ».
     * @param  array<string, true>  $administrateurs  Comptes repris qui reçoivent le rôle « administrateur ».
     * @param  list<array<string, mixed>>  $etablissements
     * @param  list<array<string, mixed>>  $sites
     * @param  list<array<string, mixed>>  $mandats
     * @param  list<int>  $numerosReserves
     * @param  list<string>  $relaisSuspendus  Comptes repris dont la suspension de relais est gardée.
     */
    public function __construct(
        public readonly array $comptes,
        public readonly array $relaisActifs,
        public readonly array $administrateurs,
        public readonly array $etablissements,
        public readonly array $sites,
        public readonly array $mandats,
        public readonly array $numerosReserves = [],
        public readonly array $relaisSuspendus = [],
    ) {}
}
