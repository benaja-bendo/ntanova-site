<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AccesController;
use App\Http\Controllers\Web\AppareilController;
use App\Http\Controllers\Web\CompteController;
use App\Http\Controllers\Web\ConnexionController;
use App\Http\Controllers\Web\GoogleController;
use App\Http\Controllers\Web\HorairesController;
use App\Http\Controllers\Web\InvitationController;
use App\Http\Controllers\Web\RecuperationController;
use App\Http\Controllers\Web\ReponseHorairesController;
use App\Http\Controllers\Web\RetraitHorairesController;
use App\Http\Controllers\Web\SecondFacteurController;
use App\Http\Middleware\ComptesAutonomes;
use App\Http\Middleware\CompteVerifie;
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

    Route::middleware(ComptesAutonomes::class)->group(function (): void {
        Route::get('/connexion/recuperation', [RecuperationController::class, 'create'])->name('recuperation')->block();
        Route::post('/connexion/recuperation', [RecuperationController::class, 'store'])->name('recuperation.store')->middleware('throttle:recuperation')->block();
        Route::get('/connexion/nouveau-mot-de-passe', [RecuperationController::class, 'edit'])->name('recuperation.edit')->block();
        Route::post('/connexion/nouveau-mot-de-passe', [RecuperationController::class, 'update'])->name('recuperation.update')->middleware('throttle:recuperation')->block();
    });

    Route::middleware('auth')->group(function (): void {
        Route::get('/connexion/code', [SecondFacteurController::class, 'create'])->name('connexion.code')->block();
        Route::post('/connexion/code', [SecondFacteurController::class, 'store'])->middleware('throttle:connexion')->name('connexion.code.store')->block();
        Route::middleware(CompteVerifie::class)->group(function (): void {
            Route::get('/compte', CompteController::class)->name('compte')->block();
            Route::get('/compte/acces', AccesController::class)->name('compte.acces')->block();
            Route::middleware(ComptesAutonomes::class)->group(function (): void {
                Route::get('/compte/appareils', [AppareilController::class, 'index'])->name('appareils')->block();
                Route::post('/compte/appareils/preparer', [AppareilController::class, 'create'])->middleware('throttle:5,1')->name('appareils.create')->block();
                Route::post('/compte/appareils', [AppareilController::class, 'store'])->middleware('throttle:5,1')->name('appareils.store')->block();
                Route::delete('/compte/appareils', [AppareilController::class, 'destroy'])->middleware('throttle:5,1')->name('appareils.destroy')->block();
                // Invitations nominatives : lire par GET, décider par POST. Le compte vient de la session, jamais du formulaire.
                Route::get('/compte/invitations', [InvitationController::class, 'index'])->name('invitations')->block();
                Route::post('/compte/invitations', [InvitationController::class, 'store'])->middleware('throttle:10,1')->name('invitations.store')->block();
                // Proposer les horaires d'un site du mandat : lire par GET, envoyer par POST, relire dans la base ensuite.
                Route::get('/compte/horaires', [HorairesController::class, 'index'])->name('horaires')->block();
                Route::get('/compte/horaires/{site}', [HorairesController::class, 'show'])->whereUuid('site')->name('horaires.site')->block();
                Route::post('/compte/horaires/{site}', [HorairesController::class, 'store'])->whereUuid('site')->middleware('throttle:10,1')->name('horaires.store')->block();
                // Retirer sa proposition : confirmer par GET (rien n'est écrit), retirer par POST.
                Route::get('/compte/horaires/{site}/retrait/{proposition}', [RetraitHorairesController::class, 'create'])->whereUuid(['site', 'proposition'])->name('horaires.retrait')->block();
                Route::post('/compte/horaires/{site}/retrait/{proposition}', [RetraitHorairesController::class, 'store'])->whereUuid(['site', 'proposition'])->middleware('throttle:10,1')->name('horaires.retirer')->block();
                // Répondre à la question de NTanova au nom de l'école : seulement par POST, depuis la page du site.
                Route::post('/compte/horaires/{site}/reponse/{proposition}', [ReponseHorairesController::class, 'store'])->whereUuid(['site', 'proposition'])->middleware('throttle:10,1')->name('horaires.repondre')->block();
            });
        });
    });
});
