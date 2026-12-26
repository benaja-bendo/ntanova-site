<?php

use App\Http\Controllers\Relais\CollecteController;
use App\Http\Middleware\ExigerCollecte;
use Illuminate\Support\Facades\Route;

Route::prefix('/api/v1')->name('terrain.')->middleware(['auth', 'verified'])->controller(CollecteController::class)->group(function () {
    Route::get('/auth/etat', 'session')->middleware('throttle:30,1,etat-collecte')->name('session');
    Route::post('/auth/deconnexion', 'quitter')->middleware('throttle:30,1,sortie-collecte')->name('quitter');
    Route::middleware([ExigerCollecte::class, 'throttle:240,1,collecte'])->group(function () {
        Route::get('/moi', 'profil')->name('profil');
        Route::get('/moi/lieux-connus', 'lieux')->name('lieux');
        Route::get('/moi/ecoles-du-pays', 'ecoles')->name('ecoles');
        Route::get('/moi/ecoles-a-completer', 'aCompleter')->name('a-completer');
        Route::get('/moi/releves', 'releves')->name('suivi');
        Route::get('/moi/releves/{releve}/photos', 'photos')->whereUuid('releve')->name('photos');
        Route::get('/moi/releves/{releve}/photos/{photo}', 'image')->whereUuid(['releve', 'photo'])->name('image');
        Route::post('/releves', 'enregistrer')->name('envoyer');
        Route::post('/contacts', 'contact')->name('contact');
        Route::put('/photos/{releve}/{photo}', 'deposer')->whereUuid(['releve', 'photo'])->name('deposer');
        Route::post('/erreurs', 'diagnostic')->name('diagnostic');
    });
});
