<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AccesController;
use App\Http\Controllers\Web\CompteController;
use App\Http\Controllers\Web\ConnexionController;
use App\Http\Controllers\Web\GoogleController;
use App\Http\Controllers\Web\SecondFacteurController;
use Illuminate\Support\Facades\Route;

// Routes avec session, cookies et protection CSRF : la connexion et les pages privées, jamais mises en cache.
// Sans barre finale (App\Routing\BarreFinale). Les pages publiques sont dans routes/public.php.
//
// Toutes bloquantes (`->block()`, https://laravel.com/docs/13.x/session#session-blocking) : deux requêtes de la même
// session passent l'une après l'autre. Sans cela, deux onglets qui renouvellent ensemble le jeton de Supabase Auth
// présenteraient le même jeton de renouvellement, et la dernière écriture de la session l'emporterait.

Route::middleware('cache.headers:no_store;private')->group(function (): void {
    Route::get('/connexion', [ConnexionController::class, 'create'])->name('connexion')->block();
    Route::post('/connexion', [ConnexionController::class, 'store'])->middleware('throttle:connexion')->name('connexion.store')->block();
    Route::get('/connexion/google', [GoogleController::class, 'create'])->middleware('throttle:10,1')->name('google')->block();
    Route::get('/connexion/google/retour', [GoogleController::class, 'store'])->middleware('throttle:10,1')->name('google.retour')->block();
    // Hors de `auth` : se déconnecter n'a pas à faire confirmer d'abord la session par le service d'identité.
    Route::post('/deconnexion', [ConnexionController::class, 'destroy'])->name('deconnexion')->block();

    Route::middleware('auth')->group(function (): void {
        Route::get('/connexion/code', [SecondFacteurController::class, 'create'])->name('connexion.code')->block();
        Route::post('/connexion/code', [SecondFacteurController::class, 'store'])->middleware('throttle:connexion')->name('connexion.code.store')->block();
        Route::get('/compte', CompteController::class)->name('compte')->block();
        Route::get('/compte/acces', AccesController::class)->name('compte.acces')->block();
    });
});
