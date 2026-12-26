<?php

namespace App\Support\Demandes;

use App\Models\Campus;
use App\Support\Enseignement;
use Carbon\CarbonInterface;

/**
 * Ce que montre le bloc « demande », le même sur tous les écrans. Tout est déjà lu et déjà écrit avec des mots :
 * le bloc ne lance aucune requête et ne décide d'aucun droit.
 */
final readonly class Demande
{
    /** @param array<string, mixed>|null $comparaison Ce que rend `ComparerRubrique` ou `ComparerFormation`. */
    public function __construct(
        public string $id,
        public string $titre,
        public string $etat,
        public string $pastille,
        public string $depuis,
        public ?string $origine = null,
        public ?string $reponse = null,
        public ?string $ecole = null,
        public ?string $lieu = null,
        public ?string $detail = null,
        public ?string $prive = null,
        public ?array $comparaison = null,
        public bool $ouverte = true,
        public ?string $urgence = null,
        public ?Geste $principal = null,
        /** Qui doit agir, quand ce n'est pas cette personne. */
        public ?string $attend = null,
        /** De quoi mener à ce qui bloque l'école, sans perdre la place : jamais donné à l'école elle-même. */
        public ?string $ecoleId = null,
        public ?Place $place = null,
    ) {}

    /** L'école, dite de la même façon sur chaque demande : le lieu, sa ville et son numéro. */
    public static function lieu(Campus $site): string
    {
        return implode(' · ', array_unique(array_filter([$site->label, $site->district, $site->city, $site->public_number ? 'nº '.$site->public_number : null])));
    }

    /** « Reçue le 21 décembre 2026, il y a 3 jours » : le jour, et l'attente dès qu'elle compte. */
    public static function depuis(string $verbe, ?CarbonInterface $instant, bool $ouverte): string
    {
        if (! $instant) {
            return '';
        }
        $jours = (int) $instant->copy()->timezone('Africa/Brazzaville')->startOfDay()->diffInDays(now('Africa/Brazzaville')->startOfDay());

        return $verbe.' le '.Enseignement::date($instant).match (true) {
            ! $ouverte || $jours < 1 => '',
            $jours === 1 => ', hier',
            default => ", il y a {$jours} jours",
        };
    }
}
