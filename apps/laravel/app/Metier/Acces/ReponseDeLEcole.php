<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Répondre au nom de l'école à la question de NTanova sur une proposition précise, d'un site précis, à la version que la
 * personne a lue, sous l'identifiant de réponse tiré à l'affichage : le même envoi rejoué ne s'écrit qu'une fois.
 */
final readonly class ReponseDeLEcole
{
    public function __construct(
        public string $site,
        public string $proposition,
        public int $version,
        public string $reponse,
        public string $texte,
    ) {}
}
