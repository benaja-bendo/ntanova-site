<?php

use App\Http\Controllers\Admin\GouvernanceController;
use App\Http\Controllers\Ecole\PromoteurController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'administration:acces', 'throttle:60,1', 'retour.a-traiter', 'relire'])->prefix('/admin/gouvernance')
    ->controller(GouvernanceController::class)->name('admin.gouvernance.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::prefix('/{ecole}')->whereUuid('ecole')->group(function () {
            Route::get('/', 'voir')->name('voir');
            Route::post('/titre', 'verifier')->name('verifier');
            Route::post('/titre/{titre}/terminer', 'terminer')->whereUuid('titre')->name('terminer');
            Route::post('/nommer', 'nommer')->name('nommer');
            Route::post('/litige', 'ouvrir')->name('ouvrir');
            Route::post('/litige/{cas}/clore', 'clore')->whereUuid('cas')->name('clore');
            Route::post('/prive/{site}', 'espace')->whereUuid('site')->name('espace');
        });
    });
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:30,1'])->prefix('/mon-ecole/promoteur/{titre}')->whereUuid('titre')
    ->controller(PromoteurController::class)->name('promoteur.')->group(function () {
        Route::post('/accepter', 'accepter')->name('accepter');
        Route::get('/', 'voir')->name('voir');
        Route::post('/nommer', 'nommer')->middleware('relire')->name('nommer');
        Route::get('/relire/{cle}', 'relire')->where('cle', '[A-Za-z0-9]{24}')->name('relire');
        Route::post('/litige', 'ouvrir')->name('ouvrir');
    });
