<?php

declare(strict_types=1);

namespace App\Metier\Acces;

use App\Metier\Annuaire\Accueil\Jour;

/** La rubrique Horaires d'un site telle que la base la rend à la personne (`my_campus_page`), et ses dernières propositions. */
final readonly class HorairesDUnSite
{
    public function __construct(
        public string $site,
        public string $ecole,
        public string $nom,
        public bool $publie,
        /** @var list<Horaire> */
        public array $horaires,
        /** `ecole`, `administration` ou null si personne ne les a encore dits. */
        public ?string $source,
        public ?Jour $ditLe,
        /**
         * La version de départ, telle que la base l'a rendue : renvoyée sans y toucher avec la proposition.
         *
         * @var array<string, mixed>
         */
        public array $base,
        public bool $entreesOuvertes,
        /** @var list<PropositionDHoraires> */
        public array $propositions,
    ) {}

    public function propositionOuverte(): ?PropositionDHoraires
    {
        foreach ($this->propositions as $p) {
            if ($p->ouverte()) {
                return $p;
            }
        }

        return null;
    }

    /** Une proposition de ce site parmi celles rendues à la personne, par son identifiant exact. */
    public function proposition(string $id): ?PropositionDHoraires
    {
        foreach ($this->propositions as $p) {
            if ($p->id === $id) {
                return $p;
            }
        }

        return null;
    }

    public function origine(): ?string
    {
        $qui = match ($this->source) {
            'ecole' => 'Dits par l’école',
            'administration' => 'Relevés par NTanova',
            default => null,
        };

        return $qui === null ? null : $qui.($this->ditLe !== null ? ' le '.$this->ditLe->court() : '');
    }
}
