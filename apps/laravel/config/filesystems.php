<?php

declare(strict_types=1);

// Aucun chemin HTTP vers storage, même avec une adresse signée.
return [
    'default' => 'local',

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
        ],
    ],
];
