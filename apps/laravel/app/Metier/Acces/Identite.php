<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * La personne connectée, telle que Supabase Auth la confirme à chaque requête privée, rattachée à son profil.
 * Aucun rôle ici : l'administration, le relais et les mandats se relisent dans la base, jamais dans un champ que la
 * personne peut modifier (`user_metadata`).
 */
final readonly class Identite
{
    public function __construct(
        public string $compte,
        public string $courriel,
        public string $nom,
        public NiveauDAuthentification $niveau,
        public bool $aUnSecondFacteur,
        public JetonDAcces $jeton,
    ) {}

    public function aPasseLeSecondFacteur(): bool
    {
        return $this->niveau === NiveauDAuthentification::DeuxFacteurs;
    }

    public function nomAffiche(): string
    {
        return $this->nom !== '' ? $this->nom : $this->courriel;
    }
}
