<?php

use App\Http\Controllers\Relais\CollecteController;
use App\Http\Middleware\ExigerCollecte;
use Illuminate\Support\Facades\Route;

Route::prefix('/api/v1')->name('terrain.')->middleware(['auth', 'verified', 'throttle:240,1'])->controller(CollecteController::class)->group(function () {
    Route::get('/auth/etat', 'session')->name('session');
    Route::post('/auth/deconnexion', 'quitter')->name('quitter');
    Route::middleware(ExigerCollecte::class)->group(function () {
        Route::get('/moi', 'profil')->name('profil');
        Route::get('/moi/lieux-connus', 'lieux')->name('lieux');
        Route::get('/moi/ecoles-du-pays', 'ecoles')->name('ecoles');
        Route::get('/moi/releves', 'releves')->name('suivi');
        Route::get('/moi/releves/{releve}/photos', 'photos')->whereUuid('releve')->name('photos');
        Route::get('/moi/releves/{releve}/photos/{photo}', 'image')->whereUuid(['releve', 'photo'])->name('image');
        Route::post('/releves', 'enregistrer')->name('envoyer');
        Route::post('/contacts', 'contact')->name('contact');
        Route::put('/photos/{releve}/{photo}', 'deposer')->whereUuid(['releve', 'photo'])->name('deposer');
        Route::post('/erreurs', 'diagnostic')->name('diagnostic');
    });
});
