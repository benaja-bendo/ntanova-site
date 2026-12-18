<?php

declare(strict_types=1);

namespace App\Actions\Acces;

use App\Metier\Acces\EnvoiDHoraires;
use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ReponseAuxHoraires;

/**
 * Envoyer une proposition d'horaires. Une seule fonction de la base : elle est la transaction, relit le mandat vivant,
 * compare la base lue à la fiche, écrit la proposition et son journal, ou rejoue le même envoi.
 */
final readonly class ProposerHoraires
{
    public function __construct(private HorairesProposes $horaires) {}

    public function handle(Identite $personne, EnvoiDHoraires $envoi): ReponseAuxHoraires
    {
        return $this->horaires->proposer($personne, $envoi);
    }
}
