<?php

namespace App\Exceptions;

use DomainException;

/**
 * Un geste sur une invitation est refusé ; le message est en français et sans donnée personnelle.
 */
class InvitationImpossible extends DomainException
{
    public static function nonAutorisee(): self
    {
        return new self('Vous n’avez pas le droit d’inviter cette personne avec ce rôle sur ce site.');
    }

    public static function trop(): self
    {
        return new self('Trop d’invitations ont été envoyées depuis une heure : réessayez plus tard.');
    }

    public static function dejaEnAttente(): self
    {
        return new self('Une invitation est déjà en attente pour cette adresse, ce site et ce rôle.');
    }

    /** L'autre adresse n'est pas dite : elle peut venir de quelqu'un d'autre. */
    public static function directionDejaInvitee(): self
    {
        return new self('Une autre personne est déjà invitée à diriger ce lieu. Il faut attendre sa réponse, la fin de cette invitation ou son annulation.');
    }

    public static function verificationManquante(): self
    {
        return new self('Indiquez le canal, la date et une note sur la vérification auprès de l’école.');
    }

    public static function gestionnaireSansSite(): self
    {
        return new self('Un gestionnaire de page est toujours rattaché à un site.');
    }

    public static function lieuInactif(): self
    {
        return new self('L’établissement ou le site est supprimé ou retiré : on ne peut plus y inviter ni y accepter d’invitation.');
    }

    public static function siteHorsEtablissement(): self
    {
        return new self('Ce site n’appartient pas à cet établissement.');
    }

    public static function compteFerme(): self
    {
        return new self('Cette personne a fermé son compte : on ne peut plus lui écrire à cette adresse. Demandez-lui son adresse actuelle, puis faites une nouvelle invitation.');
    }

    public static function motifManquant(): self
    {
        return new self('Un motif de 3 à 500 caractères est obligatoire.');
    }

    public static function adresseNonConfirmee(): self
    {
        return new self('Confirmez d’abord l’adresse de votre compte : une invitation ne s’accepte qu’avec une adresse confirmée.');
    }

    /**
     * Inconnue ou destinée à une autre adresse : la même réponse, 404, dans les deux cas.
     */
    public static function introuvable(): self
    {
        return new self('Cette invitation est introuvable.', 404);
    }

    public function estIntrouvable(): bool
    {
        return $this->getCode() === 404;
    }

    public static function expiree(): self
    {
        return new self('Cette invitation a expiré.');
    }

    public static function annulee(): self
    {
        return new self('Cette invitation a été annulée.');
    }

    public static function dejaAcceptee(): self
    {
        return new self('Cette invitation a déjà été acceptée.');
    }

    public static function invitantSansDroit(): self
    {
        return new self('La personne qui vous a invité n’a plus le droit de le faire : l’invitation est annulée.');
    }

    public static function suspensionDepuisLEnvoi(): self
    {
        return new self('Cette mission a été suspendue après l’envoi : l’invitation est annulée.');
    }

    public static function plusValable(): self
    {
        return new self('Cette invitation ne pouvait plus être acceptée : elle est annulée. Invitez de nouveau cette personne.');
    }

    public static function remplacee(): self
    {
        return new self('Une invitation plus récente existe déjà pour cette personne.');
    }

    public static function accesChange(): self
    {
        return new self('Ce que permet cet accès a changé depuis l’envoi. Invitez de nouveau cette personne pour confirmer votre choix.');
    }

    public static function datesPassees(): self
    {
        return new self('Les dates de cette invitation sont passées. Invitez de nouveau cette personne.');
    }

    public static function pasEnAttente(): self
    {
        return new self('Cette invitation n’est plus en attente.');
    }
}
