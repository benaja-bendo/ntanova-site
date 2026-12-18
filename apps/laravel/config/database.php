<?php

declare(strict_types=1);

/*
 * Seules deux connexions sont définies. Aucune n'écoute DB_URL : une adresse de base héritée du terminal ne peut pas les
 * rediriger vers une base distante.
 *   sqlite    la connexion par défaut, en mémoire : Laravel n'a aucune table à lui.
 *   annuaire  le catalogue public dans PostgreSQL, avec le rôle de lecture de Laravel, lue seulement quand
 *             NTANOVA_CATALOGUE=postgres. Pendant la migration, la base est la pile éphémère locale de
 *             `outils/recette/donnees-laravel.mjs --garder` ; AppServiceProvider refuse toute autre machine.
 */
return [
    'default' => env('DB_CONNECTION', 'sqlite'),

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', ':memory:'),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],

        'annuaire' => [
            'driver' => 'pgsql',
            'host' => env('NTANOVA_ANNUAIRE_HOTE', '127.0.0.1'),
            'port' => env('NTANOVA_ANNUAIRE_PORT', '56422'),
            'database' => env('NTANOVA_ANNUAIRE_BASE', 'postgres'),
            'username' => env('NTANOVA_ANNUAIRE_UTILISATEUR', 'ntanova_laravel_lecture'),
            'password' => env('NTANOVA_ANNUAIRE_MOT_DE_PASSE', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('NTANOVA_ANNUAIRE_SSL', 'prefer'),
        ],
    ],
];
