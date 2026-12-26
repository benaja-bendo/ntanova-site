<?php

namespace App\Support\Acces;

/**
 * Ce qu'un geste sur un accès va changer, dit avant de l'écrire : qui, quelle école, quel rôle, puis la suite en une phrase.
 * Deux conséquences égales montrent la même chose à l'écran ; si l'une change, la page se relit.
 */
final readonly class Consequence
{
    /**
     * @param  array<string, string>  $reperes  la personne, l'école et le rôle, pour ne se tromper de personne
     * @param  list<string>  $details  ce qui ne change pas, et la suite
     */
    public function __construct(
        public string $titre,
        public string $phrase,
        public array $reperes,
        public string $bouton,
        public array $details = [],
        /** Ce que l'on perd sans l'avoir voulu : une école sans direction, une personne sans aucun accès. */
        public ?string $alerte = null,
        public bool $retire = false,
        /** Le bouton qui quitte la page sans rien changer. Pour annuler quelque chose, il ne commence pas lui aussi par « Annuler ». */
        public string $renoncer = 'Annuler, ne rien changer',
        /** Le texte qui va partir, mot pour mot. */
        public ?string $citation = null,
        /** @var array{url: string, alt: string, nom: string, largeur: int, hauteur: int}|null  la photo qui va partir */
        public ?array $image = null,
    ) {}

    /** @return array<string, mixed> */
    public function valeurs(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $valeurs */
    public static function depuis(array $valeurs): self
    {
        return new self(...$valeurs);
    }
}
