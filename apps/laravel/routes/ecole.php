<?php

use App\Http\Controllers\Admin\InterventionController;
use App\Http\Controllers\Ecole\EspaceController;
use App\Http\Controllers\Ecole\HorairesController;
use App\Http\Controllers\Ecole\InvitationController as InvitationEcoleController;
use App\Http\Middleware\ChoisirMandat;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'throttle:60,1'])->controller(HorairesController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/horaires')->whereUuid(['mandat', 'site'])->group(function () {
        Route::match(['get', 'post'], '/', 'fiche')->name('horaires.fiche');
        Route::post('/{proposition}', 'reagir')->whereUuid('proposition')->name('horaires.reagir');
    });

Route::middleware(['auth', 'verified'])->controller(EspaceController::class)->group(function () {
    Route::get('/mon-compte/ecoles/{ecole}', 'choisir')->whereUuid('ecole')->name('ecole.choisir');
    Route::get(AdressesEcole::prefixe().'/{numero}', 'espaceSite')->where('numero', '[1-9][0-9]{5}')->name('ecole.page.espace');
    Route::get('/mon-ecole/mandats/{mandat}', 'espace')->whereUuid('mandat')->name('ecole.espace');
    Route::get(AdressesEcole::prefixe().'/{numero}/plus', 'plusSite')->where('numero', '[1-9][0-9]{5}')->name('ecole.page.plus');
    Route::get('/mon-ecole/mandats/{mandat}/plus', 'plus')->whereUuid('mandat')->name('ecole.plus');
});

Route::middleware(['auth', 'verified', 'throttle:60,1'])
    ->post(AdressesEcole::prefixe().'/intervention/quitter', [InterventionController::class, 'quitter'])
    ->name('ecole.intervention.quitter');

Route::middleware(['auth', 'verified', ChoisirMandat::class])
    ->prefix(AdressesEcole::prefixe().'/{numero}/invitations')->where(['numero' => '[1-9][0-9]{5}'])
    ->name('ecole.page.invitations.')->group(function () {
        Route::get('/', [InvitationEcoleController::class, 'index'])->name('index');
        Route::post('/', [InvitationEcoleController::class, 'store'])->name('store');
        Route::get('/plusieurs', [InvitationEcoleController::class, 'plusieurs'])->name('plusieurs');
        Route::get('/plusieurs/verifier', [InvitationEcoleController::class, 'verification'])->name('plusieurs.verification');
        Route::post('/plusieurs/verifier', [InvitationEcoleController::class, 'verifier'])->name('plusieurs.verifier');
        Route::post('/plusieurs', [InvitationEcoleController::class, 'envoyer'])->name('plusieurs.envoyer');
        Route::post('/{invitation}/annuler', [InvitationEcoleController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
        Route::post('/{invitation}/renvoyer', [InvitationEcoleController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
    });

Route::middleware(['auth', 'verified', ChoisirMandat::class])->prefix('mon-ecole/invitations')->name('ecole.invitations.')->group(function () {
    Route::get('/', [InvitationEcoleController::class, 'index'])->name('index');
    Route::post('/', [InvitationEcoleController::class, 'store'])->name('store');
    Route::get('/plusieurs', [InvitationEcoleController::class, 'plusieurs'])->name('plusieurs');
    Route::get('/plusieurs/verifier', [InvitationEcoleController::class, 'verification'])->name('plusieurs.verification');
    Route::post('/plusieurs/verifier', [InvitationEcoleController::class, 'verifier'])->name('plusieurs.verifier');
    Route::post('/plusieurs', [InvitationEcoleController::class, 'envoyer'])->name('plusieurs.envoyer');
    Route::post('/{invitation}/annuler', [InvitationEcoleController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationEcoleController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

require __DIR__.'/fonctions.php';
