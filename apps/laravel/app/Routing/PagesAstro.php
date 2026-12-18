<?php

declare(strict_types=1);

namespace App\Routing;

/**
 * Les adresses des pages encore servies par Astro (src/modele/pages-de-confiance.ts, services-ecoles.ts, villes.ts…).
 * Une page portée quitte cette liste pour une route nommée, et ses liens passent à route().
 */
final class PagesAstro
{
    public const string ORIENTER = '/orienter/';

    public const string ACTIVITES = '/orienter/#o-activites';

    public const string POUR_LES_ECOLES = '/pour-les-ecoles/';

    public const string REFERENCER = '/pour-les-ecoles/#referencer';

    public const string OUTILS = '/pour-les-ecoles/outils/';

    public const string VILLES = '/villes/';

    public const string METHODE = '/methode/';

    public const string MENTIONS = '/methode/#m-mentions';

    public const string DONNEES = '/donnees/';

    public const string A_PROPOS = '/a-propos/';

    public const string CONFIDENTIALITE = '/confidentialite/';

    public const string MENTIONS_LEGALES = '/mentions-legales/';

    public const string MON_COMPTE = '/mon-compte/';

    public const string DEMONSTRATION = '/demo/fiche-ecole/';

    /** La page d'une ville ou d'un arrondissement : `/ecoles/pointe-noire/loandjili/`. */
    public static function lieu(string ...$slugs): string
    {
        return '/ecoles/'.implode('/', $slugs).'/';
    }

    /** Contact, avec le code fermé de la page d'où l'on vient (adresseDArrivee, src/modele/liens-demandes.ts). */
    public static function contact(string $depuis): string
    {
        return '/contact/?'.http_build_query(['depuis' => $depuis]);
    }

    /** L'annuaire (une école manque, une erreur), avec les mêmes codes fermés. */
    public static function contribuer(string $type, string $depuis): string
    {
        return '/contribuer/?'.http_build_query(['type' => $type, 'depuis' => $depuis]);
    }
}
