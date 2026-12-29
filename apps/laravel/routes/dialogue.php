<?php

use App\Http\Controllers\DialogueController;
use App\Http\Controllers\Ecole\QuestionController;
use App\Support\AdressesEcole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Ancienne adresse d'écriture vers une école : redirige vers `/ecoles/{numero}/poser-une-question`
// en conservant le contexte (?formation=&sujet=) avant la connexion éventuelle.
Route::get('/mon-compte/messages/ecrire/{numero}', fn (Request $request, string $numero) => to_route('dialogue.ecrire', ['numero' => $numero] + $request->query()))
    ->where('numero', '[1-9][0-9]{5}')->name('dialogue.ecrire.ancien');

Route::middleware(['auth', 'verified'])->controller(DialogueController::class)
    ->prefix('/mon-compte/messages')->name('dialogue.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/ecrire/{numero}', 'envoyer')->where('numero', '[1-9][0-9]{5}')
            ->middleware('throttle:5,1,questions-ecole')->name('envoyer.ancien');
        Route::get('/{id}', 'lire')->whereUuid('id')->name('lire');
        Route::post('/{id}/message', 'message')->whereUuid('id')->middleware('throttle:5,1,questions-ecole')->name('message');
        Route::post('/{id}/suivre', 'suivre')->whereUuid('id')->middleware('throttle:5,1,questions-ecole')->name('suivre');
        Route::post('/{id}/clore', 'clore')->whereUuid('id')->middleware('throttle:30,1,retraits-ecole')->name('clore');
        Route::post('/{id}/retirer', 'retirer')->whereUuid('id')->middleware('throttle:30,1,retraits-ecole')->name('retirer');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified'])->controller(QuestionController::class)
    ->prefix(AdressesEcole::prefixe().'/{numero}/questions')->where(['numero' => '[1-9][0-9]{5}'])->name('ecole.page.questions.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{id}', 'lire')->whereUuid('id')->name('lire');
        Route::post('/{id}/repondre', 'repondre')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('repondre');
        Route::post('/{id}/clore', 'clore')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('clore');
        Route::post('/{id}/signaler', 'signaler')->whereUuid('id')->middleware('throttle:15,1,reponses-ecole')->name('signaler');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified'])->controller(QuestionController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/messages')->whereUuid('mandat')->name('ecole.dialogue.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{id}', 'lire')->whereUuid('id')->name('lire');
        Route::post('/{id}/repondre', 'repondre')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('repondre');
        Route::post('/{id}/clore', 'clore')->whereUuid('id')->middleware('throttle:30,1,reponses-ecole')->name('clore');
        Route::post('/{id}/signaler', 'signaler')->whereUuid('id')->middleware('throttle:15,1,reponses-ecole')->name('signaler');
    });
