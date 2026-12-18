<?php

declare(strict_types=1);

// Les frontières qu'un agent ne doit pas franchir, vérifiées à chaque `composer test`.

arch()->preset()->php();
arch()->preset()->security();
// Écart voulu : le métier range ses enums avec son domaine (App\Metier\Annuaire\Niveau), pas dans App\Enums.
arch()->preset()->laravel()->ignoring('App\Metier');

arch('le métier ignore HTTP, Laravel et les fournisseurs')
    ->expect('App\Metier')
    ->not->toUse(['Illuminate', 'App\Http', 'App\Infrastructure', 'App\Routing']);

arch('les contrôleurs passent par les interfaces du métier')
    ->expect('App\Http')
    ->not->toUse('App\Infrastructure');

arch('les classes sont finales, sauf les bases à étendre')
    ->expect('App')
    ->classes()
    ->toBeFinal()
    ->ignoring('App\Http\Controllers\Controller');
