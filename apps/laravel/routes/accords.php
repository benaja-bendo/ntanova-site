<?php

use App\Http\Controllers\Admin\AccordController as AccordInterne;
use App\Http\Controllers\Ecole\AccordController;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:50,1'])->controller(AccordController::class)
    ->prefix(AdressesEcole::prefixe().'/{numero}/page-publique')->where(['numero' => '[1-9][0-9]{5}'])->group(function () {
        Route::match(['get', 'post'], '/confirmer', 'fiche')->name('ecole.page.confirmer');
        Route::get('/accords/{rubrique}', 'index')->name('ecole.page.accords.index');
        Route::post('/accords/{rubrique}', 'donner')->name('ecole.page.accords.donner');
        Route::post('/accords/frais/preparer', 'preparer')->name('ecole.page.accords.preparer');
        Route::post('/accords/frais/retirer-ancien-prix', 'retirerAncienPrix')->name('ecole.page.accords.retirer-ancien-prix');
        Route::post('/accords/{rubrique}/{id}/confirmer', 'confirmer')->whereUuid('id')->name('ecole.page.accords.confirmer');
        Route::post('/accords/{rubrique}/{id}/retirer', 'retirer')->whereUuid('id')->name('ecole.page.accords.retirer');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:50,1'])->controller(AccordController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}')->whereUuid(['mandat', 'site'])->name('accords.')->group(function () {
        Route::match(['get', 'post'], '/confirmer', 'fiche')->name('confirmer');
        Route::get('/accords/{rubrique}', 'index')->name('index');
        Route::post('/accords/{rubrique}', 'donner')->name('donner');
        Route::post('/accords/frais/preparer', 'preparer')->name('preparer');
        Route::post('/accords/{rubrique}/{id}/retirer', 'retirer')->whereUuid('id')->name('retirer');
    });

Route::middleware(['auth', 'verified', 'administration', 'throttle:60,1'])->controller(AccordInterne::class)->group(function () {
    Route::get('/admin/accords', 'index')->name('admin.accords');
    Route::get('/admin/accords/sites/{site}/{rubrique}', 'site')->whereUuid('site')->name('admin.accords.site');
    Route::post('/admin/accords/sites/{site}/{rubrique}', 'noter')->middleware('retour.a-traiter')->whereUuid('site')->name('admin.accords.noter');
    Route::post('/admin/accords/sites/{site}/{rubrique}/retirer', 'retirerAncienne')->middleware('retour.a-traiter')->whereUuid('site')->name('admin.accords.retirer-ancienne');
    Route::post('/admin/accords/{id}', 'traiter')->middleware('retour.a-traiter')->whereUuid('id')->name('admin.accords.traiter');
});
