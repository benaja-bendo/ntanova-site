<?php

declare(strict_types=1);

namespace App\Metier\Acces;

/**
 * Ce que la base répond à une décision. `Indisponible` regroupe une invitation absente, d'autrui, expirée, annulée,
 * refusée, déjà servie ou dont le site n'est plus actif : la personne n'apprend rien de plus.
 */
enum ReponseAInvitation: string
{
    case Acceptee = 'acceptee';
    case Refusee = 'refusee';
    case Indisponible = 'indisponible';
    /** Le même mandat existe déjà et NTanova l'a suspendu. */
    case AccesSuspendu = 'suspendu';
    /** Refus d'une invitation que ce compte a déjà acceptée. */
    case DejaAcceptee = 'deja_acceptee';
    /** La session a été fermée, ou le second facteur manque. */
    case SessionFermee = 'session';

    public function libelle(): string
    {
        return match ($this) {
            self::Acceptee => 'Invitation acceptée. Votre accès figure ci-dessous.',
            self::Refusee => 'Invitation refusée. Aucun accès n’a été ouvert.',
            self::Indisponible => 'Cette invitation n’est plus disponible : elle a peut-être expiré, été annulée ou déjà reçu une réponse. Demandez-en une nouvelle à NTanova si besoin.',
            self::AccesSuspendu => 'Cet accès existe déjà et NTanova l’a suspendu. Écrivez à NTanova pour en savoir plus.',
            self::DejaAcceptee => 'Vous avez déjà accepté cette invitation : votre accès est ouvert. Écrivez à NTanova pour le rendre.',
            self::SessionFermee => 'Votre session a pris fin. Reconnectez-vous.',
        };
    }
}
