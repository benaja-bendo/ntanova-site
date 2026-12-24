<?php

use App\Http\Controllers\Admin\JustificatifController;
use App\Http\Controllers\Admin\SignalementController as Examen;
use App\Http\Controllers\SignalementController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:30,1'])->controller(SignalementController::class)
    ->prefix('/mon-compte/signalements')->name('signalements.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'envoyer')->name('envoyer');
        Route::post('/{id}', 'reagir')->whereUuid('id')->name('reagir');
    });

Route::middleware(['auth', 'verified', 'administration:decider', 'throttle:60,1'])->controller(Examen::class)
    ->prefix('/admin/signalements')->name('admin.signalements.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'creer')->name('creer');
        Route::get('/{id}/photos/{photo}', JustificatifController::class)->whereUuid(['id', 'photo'])->name('photo');
        Route::get('/{id}', 'examiner')->whereUuid('id')->name('examiner');
        Route::post('/{id}', 'decider')->middleware('retour.a-traiter')->whereUuid('id')->name('decider');
    });
