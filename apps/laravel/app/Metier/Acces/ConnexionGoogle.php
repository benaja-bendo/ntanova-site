<?php

declare(strict_types=1);

namespace App\Metier\Acces;

interface ConnexionGoogle
{
    /** Identifiant stable renvoyé par Google, jamais l'adresse seule. */
    public function parGoogle(string $sujet): SessionOuverte;
}
