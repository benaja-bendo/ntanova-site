<?php

use App\Http\Controllers\ArchivesController;
use App\Http\Controllers\Ecole\ArchivesController as Secretariat;
use App\Http\Middleware\ExigerEssaiScolaire;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware([ExigerEssaiScolaire::class.':archives', 'auth', 'verified', 'throttle:90,1'])->name('archives.')->group(function () {
    Route::controller(ArchivesController::class)->group(function () {
        Route::group(array_filter(['domain' => config('espaces.hotes.site')]), function () {
            Route::get('/mon-compte/corrections-archives', 'suivi')->name('suivi');
        });
        Route::get('/mon-ecole/archives/{ecole}', 'voir')->whereUuid('ecole')->name('voir');
        Route::get('/mon-ecole/archives/{acces}/document', 'document')->whereUuid('acces')->name('document');
        Route::post('/mon-ecole/archives/{acces}/correction', 'demander')->whereUuid('acces')->name('demander');
    });
    Route::controller(Secretariat::class)->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/archives')->whereUuid(['mandat', 'site'])->group(function () {
        Route::get('/', 'gestion')->name('gestion');
        Route::post('/liens/{lien}/documents/{document}', 'accorder')->whereUuid(['lien', 'document'])->name('accorder');
        Route::post('/{acces}/retirer', 'retirer')->whereUuid('acces')->name('retirer');
        Route::post('/corrections/{demande}', 'repondre')->whereUuid('demande')->name('repondre');
    });
});
