<?php

use App\Http\Controllers\Admin\MessagesController;
use App\Http\Controllers\Editorial\ContributionsController;
use App\Http\Middleware\ReponsePublique;
use Illuminate\Support\Facades\Route;

Route::get('/contribuer/fiche/{numero}.json', [ContributionsController::class, 'fiche'])
    ->where('numero', '[1-9][0-9]{5}')
    ->withoutMiddleware('web')
    ->middleware(ReponsePublique::class)
    ->name('contribuer.fiche');

Route::controller(ContributionsController::class)->group(function () {
    Route::get('/contact', 'contact')->name('contact');
    Route::get('/contact/fiche/{numero}', 'contact')->where('numero', '[1-9][0-9]{5}')->name('contact.fiche');
    Route::get('/contact/liaison', 'contact')->name('contact.liaison');
    Route::post('/contact', 'envoyer')->name('contact.envoyer');
    Route::get('/contribuer', 'contribuer')->name('contribuer');
    Route::post('/contribuer', 'envoyer')->name('contribuer.envoyer');
});

Route::middleware(['auth', 'verified', 'administration', 'role:administrateur|fondateur'])
    ->controller(MessagesController::class)
    ->prefix('/admin/messages')->name('admin.messages.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{reference}', 'detail')->name('detail');
        Route::post('/{reference}', 'agir')->middleware(['throttle:60,1', 'retour.a-traiter', 'relire'])->name('agir');
        Route::post('/{reference}/ecole', 'ecole')->middleware(['throttle:60,1', 'retour.a-traiter'])->name('ecole');
    });
