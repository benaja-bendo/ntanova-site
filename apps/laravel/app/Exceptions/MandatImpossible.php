<?php

namespace App\Exceptions;

use DomainException;

/**
 * Un geste sur un mandat est refusé ; le message est en français et sans donnée personnelle.
 */
class MandatImpossible extends DomainException
{
    public static function etablissementSupprime(): self
    {
        return new self('L’établissement est supprimé : aucun mandat ne peut y être accordé.');
    }

    public static function siteInactif(): self
    {
        return new self('Le site est supprimé ou retiré : aucun mandat ne peut y être accordé.');
    }

    public static function siteHorsEtablissement(): self
    {
        return new self('Ce site n’appartient pas à l’établissement du mandat.');
    }

    public static function gestionnaireSansSite(): self
    {
        return new self('Un gestionnaire de page est toujours rattaché à un site.');
    }

    public static function motifManquant(): self
    {
        return new self('Un motif de 3 à 500 caractères est obligatoire.');
    }

    public static function dejaSuspendu(): self
    {
        return new self('Ce mandat existe déjà mais il est suspendu : il faut le rétablir.');
    }

    public static function mandatRetire(): self
    {
        return new self('Ce mandat est retiré : il ne peut plus changer d’état.');
    }
}
