<?php

declare(strict_types=1);

return [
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
];
