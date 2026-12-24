<?php

use App\Http\Controllers\Admin\AssistanceController;
use App\Http\Controllers\AideController;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:30,1'])->controller(AideController::class)->prefix('mon-compte/aide')->name('aide.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'ouvrir')->name('ouvrir');
    Route::post('/{id}/retirer', 'retirer')->whereUuid('id')->name('retirer');
});
foreach (['assistance' => 'assister', 'acces' => 'acces'] as $file => $permission) {
    Route::middleware(['auth', 'verified', 'administration:'.$permission, 'throttle:60,1'])->controller(AssistanceController::class)
        ->prefix('admin/aide/'.$file)->name('aide.'.$file.'.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{id}', 'consulter')->whereUuid('id')->name('consulter');
            Route::post('/{id}', 'traiter')->middleware('retour.a-traiter')->whereUuid('id')->name('traiter');
        });
}
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:60,1'])->controller(AssistanceController::class)
    ->prefix(AdressesEcole::prefixe().'/{numero}/difficultes')->where(['numero' => '[1-9][0-9]{5}'])->name('ecole.page.difficultes.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{id}', 'repondre')->whereUuid('id')->name('repondre');
    });
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:60,1'])->controller(AssistanceController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/aide')->whereUuid('mandat')->name('aide.direction.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{id}', 'repondre')->whereUuid('id')->name('repondre');
    });
