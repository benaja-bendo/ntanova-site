<?php

declare(strict_types=1);

namespace App\Actions\Acces;

use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\IssueDeLaReponse;
use App\Metier\Acces\ReponseDeLEcole;

/**
 * Répondre au nom de l'école à la question de NTanova sur une proposition d'horaires. Une seule fonction de la base :
 * elle reprend la réponse historique (verrous, version, identifiant de réponse, journal) dans la même transaction. La
 * proposition repasse en relecture ; rien n'est publié.
 */
final readonly class RepondreANTanova
{
    public function __construct(private HorairesProposes $horaires) {}

    public function handle(Identite $personne, ReponseDeLEcole $reponse): IssueDeLaReponse
    {
        return $this->horaires->repondre($personne, $reponse);
    }
}
