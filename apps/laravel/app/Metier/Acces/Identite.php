<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * La personne connectée, telle que le service d’identité la confirme à chaque requête privée, rattachée à son profil.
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
        /**
         * Les facteurs TOTP vérifiés du compte (identifiant => nom de l'appareil), dans l'ordre des noms. Un compte
         * d'administration en a deux, celui de tous les jours et celui de secours : le code se rapporte à l'un d'eux.
         *
         * @var array<string, string>
         */
        public array $secondsFacteurs,
        public JetonDAcces $jeton,
        public bool $viaGoogle = false,
        public ?string $appareilUtilise = null,
        public bool $preuveRecente = false,
        public int $minimumAppareils = 1,
    ) {}

    public function aUnSecondFacteur(): bool
    {
        return $this->secondsFacteurs !== [];
    }

    public function aPasseLeSecondFacteur(): bool
    {
        return $this->niveau === NiveauDAuthentification::DeuxFacteurs;
    }

    public function nomAffiche(): string
    {
        return $this->nom !== '' ? $this->nom : $this->courriel;
    }
}
