<?php

namespace App\Actions\Recherche;

/** Ce que devient une recherche sans réponse. */
final readonly class Relecture
{
    /**
     * @param  Criteres  $base  les mots tapés, avec leurs seules corrections sûres : le départ des autres pistes
     * @param  Criteres|null  $retenus  la correction évidente, à appliquer et à dire
     * @param  list<Criteres>  $possibles  les corrections à proposer sans choisir
     */
    public function __construct(public Criteres $base, public ?Criteres $retenus = null, public array $possibles = []) {}
}
