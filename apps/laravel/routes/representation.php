<?php

use App\Http\Controllers\Admin\RepresentationController as Verification;
use App\Http\Controllers\RepresentationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:30,1'])->controller(RepresentationController::class)
    ->prefix('/mon-compte/representation')->name('representation.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'envoyer')->name('envoyer');
        Route::post('/{id}', 'reagir')->whereUuid('id')->name('reagir');
    });

Route::middleware(['auth', 'verified', 'administration:acces', 'throttle:60,1'])->controller(Verification::class)
    ->prefix('/admin/representation')->name('admin.representation.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{id}', 'decider')->middleware(['retour.a-traiter', 'relire'])->whereUuid('id')->name('decider');
    });
