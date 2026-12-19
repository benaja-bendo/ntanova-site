<?php

use App\Http\Controllers\Ecole\AffectationController;
use App\Http\Controllers\EnseignementController;
use App\Http\Controllers\ResultatController;
use App\Http\Middleware\ExigerEssaiScolaire;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware([ExigerEssaiScolaire::class.':professeur', 'auth', 'verified', 'throttle:120,1'])->name('enseignement.')->group(function () {
    Route::controller(AffectationController::class)->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/affectations')->whereUuid(['mandat', 'site'])->group(function () {
        Route::get('/', 'index')->name('equipe');
        Route::post('/', 'inviter')->name('inviter');
        Route::post('/{cours}/retirer', 'retirer')->whereUuid('cours')->name('retirer');
    });
    Route::post('/mon-ecole/cours/{cours}/resultats/{inscription}', ResultatController::class)->whereUuid(['cours', 'inscription'])->name('resultat');
    Route::controller(EnseignementController::class)->group(function () {
        Route::group(array_filter(['domain' => config('espaces.hotes.site')]), function () {
            Route::get('/mon-compte/enseignement', 'index')->name('index');
            Route::post('/mon-compte/enseignement/{cours}', 'repondre')->whereUuid('cours')->name('repondre');
        });
        Route::get('/mon-ecole/cours/{cours}', 'cours')->whereUuid('cours')->name('cours');
        Route::post('/mon-ecole/cours/{cours}/appel/{inscription}', 'appel')->whereUuid(['cours', 'inscription'])->name('appel');
    });
});
