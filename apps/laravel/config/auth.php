<?php

declare(strict_types=1);

/*
 * Publié par `php artisan config:publish auth`, puis adapté (lot 10 bis).
 *
 * Pendant la coexistence, les comptes et les mots de passe restent chez Supabase Auth : Laravel n'a ni table de
 * comptes, ni fournisseur Eloquent, ni réinitialisation de mot de passe. Le garde `web` (pilote `supabase`, déclaré
 * dans AppServiceProvider) relit les jetons gardés dans la session, fait confirmer la session par Auth une seule fois
 * par requête, puis donne la personne à Auth::user(), $request->user(), aux Gates et aux directives de Blade.
 * Documentation : https://laravel.com/docs/13.x/authentication#adding-custom-guards
 */

return [

    'defaults' => [
        'guard' => 'web',
        // Aucun courtier de mots de passe : la récupération du mot de passe reste chez Supabase Auth.
        'passwords' => null,
    ],

    'guards' => [
        'web' => [
            'driver' => 'supabase',
        ],
    ],

    'providers' => [],

    'passwords' => [],

    'password_timeout' => 10800,

];
