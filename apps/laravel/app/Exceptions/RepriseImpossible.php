<?php

namespace App\Exceptions;

use DomainException;

/**
 * La reprise depuis Supabase est refusée ou arrêtée ; le message est en français et ne contient
 * ni adresse e-mail ni nom : au plus des identifiants et des nombres.
 */
class RepriseImpossible extends DomainException
{
    public static function sourceNonConfiguree(): self
    {
        return new self('Aucune source : renseigner REPRISE_SOURCE_URL dans .env (base locale restaurée d’une sauvegarde).');
    }

    public static function sourceDistante(): self
    {
        return new self('La source n’est pas locale (127.0.0.1, localhost, ::1 ou socket) : restaurer d’abord une sauvegarde dans une base locale, puis lancer l’outil dessus. Passer outre avec --source-distante est déconseillé.');
    }

    public static function sourceEgaleALaCible(): self
    {
        return new self('La source est la base de l’application elle-même : refusé.');
    }

    public static function sourceIllisible(): self
    {
        return new self('La source n’a pas le schéma attendu (auth.users, public.profiles, public.relais, prive.admins, public.school_memberships…) : est-ce bien une copie de la base Supabase ?');
    }

    /**
     * @param  list<string>  $tables
     */
    public static function ciblesNonVides(array $tables): self
    {
        return new self('Tables cibles non vides : '.implode(', ', $tables).'. Pour ajouter seulement les identifiants manquants, sans rien modifier, utiliser --reprendre.');
    }

    /**
     * @param  list<list<string>>  $groupes  Les identifiants de comptes qui se disputent une même adresse (une fois mise en minuscules).
     */
    public static function collisionDAdresses(array $groupes): self
    {
        $lignes = array_map(fn (array $ids): string => implode(' + ', $ids), $groupes);

        return new self('Arrêt : des comptes partagent la même adresse une fois mise en minuscules ('.count($groupes).' groupe(s)). À résoudre dans la source, puis relancer. Comptes : '.implode(' ; ', $lignes).'.');
    }

    /**
     * @param  list<string>  $ids
     */
    public static function adresseDejaPriseDansLaCible(array $ids): self
    {
        return new self('Arrêt : '.count($ids).' compte(s) de la source ont une adresse déjà portée par un autre compte de la cible. Comptes : '.implode(', ', $ids).'.');
    }

    public static function ecritureRefusee(string $classe, ?string $sqlstate): self
    {
        return new self('Écriture refusée par la base cible, rien n’est écrit ('.$classe.($sqlstate !== null ? ', SQLSTATE '.$sqlstate : '').').');
    }
}
