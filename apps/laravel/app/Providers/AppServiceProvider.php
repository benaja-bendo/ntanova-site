<?php

namespace App\Providers;

use App\Actions\Identite\ConnexionNavigateur;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passport::ignoreRoutes();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, [ConnexionNavigateur::class, 'identifier']);
        Event::listen(Logout::class, [ConnexionNavigateur::class, 'quitter']);
        Passport::tokensCan(['connexion' => 'Identifier le titulaire de cette connexion']);
        Passport::tokensExpireIn(now()->addMinute());
        Passport::refreshTokensExpireIn(now()->addMinute());
    }
}
