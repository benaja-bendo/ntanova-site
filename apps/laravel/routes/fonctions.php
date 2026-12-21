<?php

use App\Http\Controllers\Ecole\FonctionsController;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:60,1'])->prefix(AdressesEcole::prefixe().'/{numero}/fonctions')
    ->where(['numero' => '[1-9][0-9]{5}'])->controller(FonctionsController::class)->name('ecole.page.fonctions.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'adapter')->name('adapter');
    });

Route::middleware(['auth', 'verified', 'throttle:60,1'])->prefix('/mon-ecole/mandats/{mandat}/fonctions')->whereUuid('mandat')
    ->controller(FonctionsController::class)->name('fonctions.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'adapter')->name('adapter');
    });
