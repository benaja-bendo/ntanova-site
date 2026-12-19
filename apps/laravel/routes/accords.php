<?php

use App\Http\Controllers\Admin\AccordController as AccordInterne;
use App\Http\Controllers\Ecole\AccordController;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:50,1'])->controller(AccordController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}')->whereUuid(['mandat', 'site'])->name('accords.')->group(function () {
        Route::match(['get', 'post'], '/confirmer', 'fiche')->name('confirmer');
        Route::get('/accords/{rubrique}', 'index')->name('index');
        Route::post('/accords/{rubrique}', 'donner')->name('donner');
        Route::post('/accords/{rubrique}/{id}/retirer', 'retirer')->whereUuid('id')->name('retirer');
    });

Route::middleware(['auth', 'verified', 'administration', 'throttle:60,1'])->controller(AccordInterne::class)->group(function () {
    Route::get('/admin/accords', 'index')->name('admin.accords');
    Route::post('/admin/accords/{id}', 'traiter')->whereUuid('id')->name('admin.accords.traiter');
});
