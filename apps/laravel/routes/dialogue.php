<?php

use App\Http\Controllers\DialogueController;
use App\Http\Controllers\Ecole\QuestionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->controller(DialogueController::class)
    ->prefix('/mon-compte/messages')->name('dialogue.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/ecrire/{numero}', 'ecrire')->where('numero', '[1-9][0-9]{5}')->name('ecrire');
        Route::post('/ecrire/{numero}', 'envoyer')->where('numero', '[1-9][0-9]{5}')
            ->middleware('throttle:5,1,questions-ecole')->name('envoyer');
        Route::get('/{id}', 'lire')->whereUuid('id')->name('lire');
        Route::post('/{id}/suivre', 'suivre')->whereUuid('id')->middleware('throttle:5,1,questions-ecole')->name('suivre');
        Route::post('/{id}/clore', 'clore')->whereUuid('id')->middleware('throttle:30,1,retraits-ecole')->name('clore');
        Route::post('/{id}/retirer', 'retirer')->whereUuid('id')->middleware('throttle:30,1,retraits-ecole')->name('retirer');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified'])->controller(QuestionController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/messages')->whereUuid('mandat')->name('ecole.dialogue.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{id}', 'lire')->whereUuid('id')->name('lire');
        Route::post('/{id}/repondre', 'repondre')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('repondre');
        Route::post('/{id}/clore', 'clore')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('clore');
        Route::post('/{id}/signaler', 'signaler')->whereUuid('id')->middleware('throttle:15,1,reponses-ecole')->name('signaler');
    });
