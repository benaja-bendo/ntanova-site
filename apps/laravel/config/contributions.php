<?php

return [
    'ouvertes' => env('FORMULAIRES_OUVERTS', in_array(env('APP_ENV'), ['local', 'testing'], true)),
    'courriel' => env('PUBLIC_CONTACT_EMAIL'),
    'whatsapp' => env('PUBLIC_WHATSAPP'),
    'alerte' => env('DESTINATAIRE_MESSAGES'),
    'responsable' => env('PUBLIC_RESPONSABLE'),
    'hebergement' => env('PUBLIC_HEBERGEMENT'),
    'stockage' => env('PUBLIC_STOCKAGE'),
];
