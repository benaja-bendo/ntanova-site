<?php

declare(strict_types=1);

/*
 * Seule la connexion SQLite est redéfinie ; les autres gardent les réglages par défaut de Laravel.
 * Elle n'écoute pas DB_URL : une adresse de base héritée du terminal ne peut pas la rediriger vers une base distante.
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
    ],
];
