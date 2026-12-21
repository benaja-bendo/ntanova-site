<?php

use App\Http\Controllers\DepartController;
use App\Http\Controllers\Ecole\EquipeController;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:60,1'])->controller(EquipeController::class)
    ->prefix(AdressesEcole::prefixe().'/{numero}/equipe')->where(['numero' => '[1-9][0-9]{5}'])->name('ecole.page.equipe.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/inviter', 'inviter')->name('inviter');
        Route::post('/{membre}', 'modifier')->whereUuid('membre')->name('modifier');
        Route::post('/{membre}/questions', 'questions')->whereUuid('membre')->name('questions');
        Route::get('/{membre}/historique', 'historique')->whereUuid('membre')->name('historique');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:60,1'])->controller(EquipeController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/equipe')->whereUuid('mandat')->name('equipe.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/inviter', 'inviter')->name('inviter');
        Route::post('/{membre}', 'modifier')->whereUuid('membre')->name('modifier');
        Route::post('/{membre}/questions', 'questions')->whereUuid('membre')->name('questions');
        Route::get('/{membre}/historique', 'historique')->whereUuid('membre')->name('historique');
    });

Route::middleware(['auth', 'verified', 'throttle:30,1'])->controller(DepartController::class)
    ->prefix('/mon-compte/acces')->name('acces.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{ecole}/depart', 'consequences')->whereUuid('ecole')->name('consequences');
        Route::post('/{ecole}/depart', 'quitter')->whereUuid('ecole')->name('quitter');
    });
