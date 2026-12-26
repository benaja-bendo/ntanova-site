<?php

namespace App\Support\Demandes;

use Carbon\CarbonInterface;

/** Une ligne de l'accueil de l'administration : assez pour choisir, rien de privé, aucun droit décidé ici. */
final readonly class LigneATraiter
{
    public function __construct(
        /** « source.identifiant » : la même demande dans l'adresse et dans la page. */
        public string $cle,
        public string $nom,
        public string $changement,
        public ?string $lieu,
        public CarbonInterface $depuis,
        public string $filtre,
        public string $icone,
        public ?string $etat = null,
        public bool $retrait = false,
        /** Pourquoi cette personne ne peut pas décider elle-même. */
        public ?string $empechement = null,
        /** Aucune adresse quand l'écran lui répondrait non. */
        public ?string $adresse = null,
        public ?string $siteId = null,
        public ?string $institutionId = null,
        public ?int $numero = null,
        /** Publiée, mais la page ne la montre pas encore. */
        public bool $enEchec = false,
        /** Pour une page entière : ce que cette personne peut en faire maintenant. */
        public ?string $geste = null,
    ) {}

    public function attente(): string
    {
        $jours = (int) $this->depuis->copy()->timezone('Africa/Brazzaville')->startOfDay()->diffInDays(now('Africa/Brazzaville')->startOfDay());

        return match (true) {
            $jours < 1 => 'Aujourd’hui',
            $jours === 1 => 'Hier',
            default => "Il y a {$jours} jours",
        };
    }
}
