<?php

declare(strict_types=1);

return [
    /*
     * Les pages publiques portent « noindex » tant que la bascule du site public vers Laravel n'est pas décidée.
     */
    'indexable' => (bool) env('NTANOVA_INDEXABLE', false),
];
