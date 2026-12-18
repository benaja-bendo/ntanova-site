<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/** Relire dans la base, au nom de la personne, ce que ses accès sont aujourd'hui (administration, relais, mandats). */
interface RelectureDesAcces
{
    /** @throws SessionFermee|ServiceDIdentiteIndisponible */
    public function pour(Identite $identite): AccesConstates;
}
