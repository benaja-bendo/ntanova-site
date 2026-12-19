<?php

use App\Http\Controllers\Ecole\ScolariteController as Secretariat;
use App\Http\Controllers\FamilleController;
use App\Http\Controllers\ScolariteController;
use App\Http\Middleware\ExigerEssaiScolaire;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware([ExigerEssaiScolaire::class.':famille', 'auth', 'verified', 'throttle:90,1'])->name('famille.')->group(function () {
    Route::controller(ScolariteController::class)->group(function () {
        Route::group(array_filter(['domain' => config('espaces.hotes.site')]), function () {
            Route::get('/mon-compte/famille', 'demandes')->name('demandes');
            Route::post('/mon-compte/famille', 'demander')->name('demander');
            Route::post('/mon-compte/famille/{lien}', 'repondre')->whereUuid('lien')->name('repondre');
        });
    });
    Route::controller(FamilleController::class)->group(function () {
        Route::get('/mon-ecole/famille/{lien}', 'enfant')->whereUuid('lien')->name('enfant');
        Route::get('/mon-ecole/famille/{lien}/avis/{type}/{element}', 'avis')->whereUuid(['lien', 'element'])->whereIn('type', ['documents', 'presences', 'resultats'])->name('avis');
    });
    Route::controller(Secretariat::class)->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/famille')->whereUuid(['mandat', 'site'])->group(function () {
        Route::post('/{inscription}/inviter', 'inviter')->whereUuid('inscription')->name('inviter');
        Route::post('/demandes/{lien}', 'traiter')->whereUuid('lien')->name('traiter');
    });
});
