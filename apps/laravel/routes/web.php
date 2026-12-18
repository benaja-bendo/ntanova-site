<?php

declare(strict_types=1);

use App\Http\Controllers\Web\CompteController;
use App\Http\Controllers\Web\ConnexionController;
use App\Http\Controllers\Web\SecondFacteurController;
use App\Http\Middleware\AuthentifierLaPersonne;
use Illuminate\Support\Facades\Route;

// Routes avec session, cookies et protection CSRF : la connexion et les pages privées, jamais mises en cache.
// Sans barre finale (App\Routing\BarreFinale). Les pages publiques sont dans routes/public.php.

Route::middleware('cache.headers:no_store;private')->group(function (): void {
    Route::get('/connexion', [ConnexionController::class, 'create'])->name('connexion');
    Route::post('/connexion', [ConnexionController::class, 'store'])->middleware('throttle:connexion')->name('connexion.store');

    Route::middleware(AuthentifierLaPersonne::class)->group(function (): void {
        Route::get('/connexion/code', [SecondFacteurController::class, 'create'])->name('connexion.code');
        Route::post('/connexion/code', [SecondFacteurController::class, 'store'])->middleware('throttle:connexion')->name('connexion.code.store');
        Route::post('/deconnexion', [ConnexionController::class, 'destroy'])->name('deconnexion');
        Route::get('/compte', CompteController::class)->name('compte');
    });
});
