<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Un envoi d'horaires. L'identifiant est tiré à l'affichage du formulaire et gardé avec la base lue : un double clic, un
 * second onglet de la même page ou une réponse perdue rejouent le même envoi ; un autre contenu sous lui est un conflit.
 */
final readonly class EnvoiDHoraires
{
    public function __construct(
        public string $envoi,
        public string $site,
        /** @var array<string, mixed> */
        public array $base,
        /** @var list<Horaire> */
        public array $horaires,
    ) {}

    /** Rien ne change par rapport à la base lue. */
    public function inchange(): bool
    {
        $avant = Horaire::dansLOrdre($this->base['shifts'] ?? []);

        return $avant === Horaire::dansLOrdre(array_map(fn (Horaire $h) => $h->value, $this->horaires));
    }
}
