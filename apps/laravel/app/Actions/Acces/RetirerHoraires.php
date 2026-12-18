<?php

declare(strict_types=1);

namespace App\Actions\Acces;

use App\Metier\Acces\HorairesProposes;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ReponseAuRetrait;
use App\Metier\Acces\RetraitDHoraires;

/**
 * Retirer sa proposition d'horaires. Une seule fonction de la base : elle reprend le retrait historique (verrous, version,
 * idempotence) et son journal dans la même transaction. Les horaires en vigueur ne changent pas.
 */
final readonly class RetirerHoraires
{
    public function __construct(private HorairesProposes $horaires) {}

    public function handle(Identite $personne, RetraitDHoraires $retrait): ReponseAuRetrait
    {
        return $this->horaires->retirer($personne, $retrait);
    }
}
