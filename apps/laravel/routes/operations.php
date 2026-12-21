<?php

use App\Http\Controllers\Admin\CatalogueController;
use App\Http\Controllers\Admin\MissionsController;
use App\Http\Controllers\Admin\PaieRelaisController;
use App\Http\Controllers\Admin\TraficController;
use App\Http\Controllers\Admin\UtilisateursController;
use Illuminate\Support\Facades\Route;

Route::get('/admin/trafic', TraficController::class)
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->name('admin.trafic.index');

Route::middleware(['auth', 'verified', 'administration:decider', 'throttle:60,1'])->group(function () {
    Route::prefix('/admin/missions')->name('admin.missions.')->controller(MissionsController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'confier')->name('confier');
        Route::post('/{mission}/clore', 'clore')->whereUuid('mission')->name('clore');
    });

    Route::prefix('/admin/paie')->name('admin.paie.')->controller(PaieRelaisController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/gains', 'ajouterGain')->name('gains.ajouter');
        Route::post('/gains/{credit}/annuler', 'annulerGain')->whereUuid('credit')->name('gains.annuler');
        Route::post('/versements', 'verser')->name('versements.enregistrer');
        Route::post('/versements/{transfert}/annuler', 'annulerVersement')->whereUuid('transfert')->name('versements.annuler');
    });

    Route::prefix('/admin/catalogue')->name('admin.catalogue.')->controller(CatalogueController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'creer')->name('creer');
    });
});

Route::middleware(['auth', 'verified', 'administration:acces', 'throttle:60,1'])
    ->prefix('/admin/utilisateurs')->name('admin.utilisateurs.')->controller(UtilisateursController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{compte}/dialogue', 'basculerDialogue')->whereUuid('compte')->name('dialogue');
    });
