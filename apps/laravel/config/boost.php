<?php

declare(strict_types=1);

// NTanova ne se déploie pas sur Laravel Cloud : ni consigne ni compétence à ce sujet pour les agents.
return [
    'guidelines' => [
        'exclude' => ['deployments'],
    ],
    'skills' => [
        'exclude' => ['deploying-to-cloud'],
    ],
];
