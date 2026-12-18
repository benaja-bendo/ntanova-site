<?php

declare(strict_types=1);

return [
    'comptes' => [
        'pilote' => env('NTANOVA_COMPTES', 'laravel'),
        'mdp' => env('NTANOVA_COMPTES_MDP', ''),
        'cle' => env('NTANOVA_COMPTES_CLE', ''),
        // 56622 : la base autonome en cours ; 56632 : la copie jetable de `postgres-laravel.sh essai`.
        'port' => (int) env('NTANOVA_COMPTES_PORT', 56622),
    ],
    /*
     * Les pages publiques portent « noindex » tant que la bascule du site public vers Laravel n'est pas décidée.
     */
    'indexable' => (bool) env('NTANOVA_INDEXABLE', false),

    /*
     * L'adresse publique du site, celle des liens canoniques et des aperçus de lien (`site` d'astro.config.mjs).
     */
    'site' => (string) env('NTANOVA_SITE', 'https://ntanova.com'),

    /*
     * Les réglages publics du site Astro (PUBLIC_WHATSAPP, PUBLIC_FORMULAIRES, PUBLIC_ESPACE_ECOLE), mêmes valeurs par défaut.
     * Le numéro WhatsApp n'est jamais écrit dans le dépôt : sans lui, les portes WhatsApp disparaissent.
     */
    'whatsapp' => (string) env('NTANOVA_WHATSAPP', ''),
    'formulaires_ouverts' => env('NTANOVA_FORMULAIRES', 'fermes') === 'ouverts',
    'espace_ecole_ouvert' => env('NTANOVA_ESPACE_ECOLE', 'ferme') === 'ouvert',

    /*
     * Qui répond (PUBLIC_RESPONSABLE, PUBLIC_CONTACT_EMAIL) : jamais écrits dans le dépôt. Sans eux, les pages légales
     * montrent la mention « à compléter », comme le site Astro.
     */
    'responsable' => (string) env('NTANOVA_RESPONSABLE', ''),
    'contact_email' => (string) env('NTANOVA_CONTACT_EMAIL', ''),

    /*
     * La source du catalogue public, choisie explicitement : `fictif` (par défaut, sans base) ou `postgres` (la connexion
     * `annuaire`, en lecture seule). Toute autre valeur arrête l'application plutôt que de choisir à sa place.
     */
    'catalogue' => (string) env('NTANOVA_CATALOGUE', 'fictif'),

    /*
     * La Data API de Supabase, par laquelle Laravel appelle les fonctions de la base au nom de la personne connectée
     * (`App\Infrastructure\Supabase\DataApi`). Pendant la migration, seulement la pile éphémère locale : toute autre
     * adresse arrête l'application. La clé publique n'est pas un secret, mais elle n'est écrite que dans `.env`.
     */
    'donnees' => [
        'url' => (string) env('NTANOVA_DONNEES_URL', 'http://127.0.0.1:56421'),
        'cle_publique' => (string) env('NTANOVA_DONNEES_CLE_PUBLIQUE', ''),
    ],

    // La session de Supabase Auth gardée par Laravel (lot 10 bis) : le jeton d'accès est renouvelé quand il expire dans
    // moins de tant de secondes. 60 par défaut ; un essai sur serveur le pousse au-delà de la durée du jeton pour
    // renouveler à chaque requête (SessionsSurServeurTest).
    'session' => [
        'marge_de_renouvellement' => max(0, (int) env('NTANOVA_MARGE_DE_RENOUVELLEMENT', 60)),
    ],
];
