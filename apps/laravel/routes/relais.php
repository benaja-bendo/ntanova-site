<?php

use App\Http\Controllers\Admin\RelaisController;
use App\Http\Controllers\CandidatureController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:60,1'])->controller(CandidatureController::class)->group(function () {
    Route::get('/mon-compte/candidature', 'index')->name('candidature.index');
    Route::post('/mon-compte/candidature', 'demander')->name('candidature.demander');
    Route::post('/mon-compte/candidature/{demande}/retirer', 'retirer')->whereUuid('demande')->name('candidature.retirer');
    if (! config('espaces.hotes')) {
        Route::get('/relais', 'espace')->name('relais');
        Route::post('/relais', 'relever')->name('relais.relever');
    }
});
// Lire : le contrôleur choisit ce que chacun voit, selon ses droits.
Route::middleware(['auth', 'verified', 'administration', 'throttle:60,1'])->controller(RelaisController::class)->group(function () {
    Route::get('/admin/relais', 'index')->name('admin.relais');
    Route::get('/admin/relais/{compte}', 'voir')->whereUuid('compte')->name('admin.relais.voir');
});
Route::middleware(['auth', 'verified', 'administration:acces', 'throttle:60,1'])->controller(RelaisController::class)->group(function () {
    Route::post('/admin/relais/comptes/{compte}/suspendre', 'suspendre')->middleware(['retour.a-traiter', 'relire'])->whereUuid('compte')->name('admin.relais.suspendre');
    Route::post('/admin/relais/{demande}', 'traiter')->middleware(['retour.a-traiter', 'relire'])->whereUuid('demande')->name('admin.relais.traiter');
});
