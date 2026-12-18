<?php

// La branche démarre sans connexion externe, y compris si DB_URL est héritée du terminal.
return [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ],
    ],
];
