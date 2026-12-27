<?php

use App\Http\Controllers\Ecole\ScolariteController as Secretariat;
use App\Http\Controllers\ScolariteController;
use App\Http\Middleware\ExigerEssaiScolaire;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware([ExigerEssaiScolaire::class, 'auth', 'verified', 'throttle:90,1'])->name('scolarite.')->group(function () {
    Route::controller(ScolariteController::class)->group(function () {
        Route::group(array_filter(['domain' => config('espaces.hotes.site')]), function () {
            Route::get('/mon-compte/inscriptions', 'demandes')->name('demandes');
            Route::post('/mon-compte/inscriptions', 'demander')->name('demander');
            Route::post('/mon-compte/inscriptions/{lien}', 'repondre')->whereUuid('lien')->name('repondre');
        });
        Route::get('/mon-ecole/etudiant/{lien}', 'etudiant')->whereUuid('lien')->name('etudiant');
        Route::get('/mon-ecole/etudiant/{lien}/documents/{document}', 'document')->whereUuid(['lien', 'document'])->name('document');
    });
    Route::controller(Secretariat::class)->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/dossiers')
        ->whereUuid(['mandat', 'site'])->group(function () {
            Route::get('/', 'gestion')->name('gestion');
            Route::post('/', 'inscrire')->name('inscrire');
            Route::post('/{inscription}/classe', 'changerDeClasse')->whereUuid('inscription')->name('classe');
            Route::post('/{inscription}/clore', 'clore')->whereUuid('inscription')->name('clore');
            Route::post('/{inscription}/inviter', 'inviter')->whereUuid('inscription')->name('inviter');
            Route::post('/{inscription}/documents', 'document')->whereUuid('inscription')->name('valider');
            Route::post('/documents/{document}/retirer', 'retirerDocument')->whereUuid('document')->name('retirerDocument');
            Route::post('/demandes/{lien}', 'traiter')->whereUuid('lien')->name('traiter');
        });
});
