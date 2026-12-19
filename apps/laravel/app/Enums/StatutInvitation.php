<?php

namespace App\Enums;

enum StatutInvitation: string
{
    case EnAttente = 'en_attente';
    case Acceptee = 'acceptee';
    case Annulee = 'annulee';
    case Expiree = 'expiree';

    public function libelle(): string
    {
        return match ($this) {
            self::EnAttente => 'En attente',
            self::Acceptee => 'Acceptée',
            self::Annulee => 'Annulée',
            self::Expiree => 'Expirée',
        };
    }
}
