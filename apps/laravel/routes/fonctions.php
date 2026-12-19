<?php

use App\Http\Controllers\Ecole\FonctionsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:60,1'])->prefix('/mon-ecole/mandats/{mandat}/fonctions')->whereUuid('mandat')
    ->controller(FonctionsController::class)->name('fonctions.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'adapter')->name('adapter');
    });
