<?php

use App\Http\Controllers\Admin\InvitationController as InvitationAdministrationController;
use App\Http\Controllers\Admin\RelectureController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\AppareilSecoursController;
use App\Http\Controllers\ConnexionGoogleController;
use App\Http\Controllers\Ecole\EspaceController;
use App\Http\Controllers\Ecole\HorairesController;
use App\Http\Controllers\Ecole\InvitationController as InvitationEcoleController;
use App\Http\Controllers\InvitationRecueController;
use App\Http\Controllers\MonCompteController;
use App\Http\Middleware\ChoisirMandat;
use Illuminate\Support\Facades\Route;

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::get('/connexion/google', [ConnexionGoogleController::class, 'depart'])->name('google.depart');
    Route::get('/connexion/google/retour', [ConnexionGoogleController::class, 'retour'])->name('google.retour');
});

Route::middleware(['auth', 'verified', 'password.confirm', 'throttle:5,1'])
    ->controller(AppareilSecoursController::class)->prefix('mon-compte/appareil')->name('appareil.')->group(function () {
        Route::post('preparer', 'preparer')->name('preparer');
        Route::post('confirmer', 'confirmer')->name('confirmer');
        Route::post('perte', 'perte')->name('perte');
    });

Route::get('/', function () {
    return view('welcome');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/mon-compte', [MonCompteController::class, 'show'])->name('mon-compte');

    Route::post('/mon-compte/invitations/{invitation}/accepter', [InvitationRecueController::class, 'accepter'])
        ->whereUuid('invitation')->name('mon-compte.invitations.accepter');
    Route::post('/mon-compte/invitations/{invitation}/refuser', [InvitationRecueController::class, 'refuser'])
        ->whereUuid('invitation')->name('mon-compte.invitations.refuser');
});

Route::middleware(['auth', 'verified', 'throttle:60,1'])->controller(HorairesController::class)
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/horaires')->whereUuid(['mandat', 'site'])->group(function () {
        Route::match(['get', 'post'], '/', 'fiche')->name('horaires.fiche');
        Route::post('/{proposition}', 'reagir')->whereUuid('proposition')->name('horaires.reagir');
    });

Route::middleware(['auth', 'verified', 'administration:relire'])->controller(RelectureController::class)->group(function () {
    Route::get('/admin/relecture', 'index')->name('admin.relecture');
    Route::post('/admin/relecture/{proposition}', 'agir')->whereUuid('proposition')->name('admin.relecture.agir');
});

Route::view('/admin', 'admin')
    ->middleware(['auth', 'verified', 'administration'])
    ->name('admin');

Route::middleware(['auth', 'verified', 'administration:acces'])->group(function () {
    Route::get('/admin/fonctions', [RoleController::class, 'index'])->name('admin.roles');
    Route::post('/admin/fonctions', [RoleController::class, 'modifier'])->middleware('throttle:30,1')->name('admin.roles.modifier');
});

Route::middleware(['auth', 'verified', 'administration:acces'])->prefix('admin/invitations')->name('admin.invitations.')->group(function () {
    Route::middleware(['guest', 'throttle:10,1'])->group(function () {
        Route::get('/connexion/google', [ConnexionGoogleController::class, 'depart'])->name('google.depart');
        Route::get('/connexion/google/retour', [ConnexionGoogleController::class, 'retour'])->name('google.retour');
    });

    Route::middleware(['auth', 'verified', 'password.confirm', 'throttle:5,1'])
        ->controller(AppareilSecoursController::class)->prefix('mon-compte/appareil')->name('appareil.')->group(function () {
            Route::post('preparer', 'preparer')->name('preparer');
            Route::post('confirmer', 'confirmer')->name('confirmer');
            Route::post('perte', 'perte')->name('perte');
        });

    Route::get('/', [InvitationAdministrationController::class, 'index'])->name('index');
    Route::post('/', [InvitationAdministrationController::class, 'store'])->name('store');
    Route::post('/{invitation}/annuler', [InvitationAdministrationController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationAdministrationController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

Route::middleware(['auth', 'verified'])->controller(EspaceController::class)->group(function () {
    Route::get('/mon-compte/ecoles/{ecole}', 'choisir')->whereUuid('ecole')->name('ecole.choisir');
    Route::get('/mon-ecole/mandats/{mandat}', 'espace')->whereUuid('mandat')->name('ecole.espace');
});

Route::middleware(['auth', 'verified', ChoisirMandat::class])->prefix('mon-ecole/invitations')->name('ecole.invitations.')->group(function () {
    Route::middleware(['guest', 'throttle:10,1'])->group(function () {
        Route::get('/connexion/google', [ConnexionGoogleController::class, 'depart'])->name('google.depart');
        Route::get('/connexion/google/retour', [ConnexionGoogleController::class, 'retour'])->name('google.retour');
    });

    Route::middleware(['auth', 'verified', 'password.confirm', 'throttle:5,1'])
        ->controller(AppareilSecoursController::class)->prefix('mon-compte/appareil')->name('appareil.')->group(function () {
            Route::post('preparer', 'preparer')->name('preparer');
            Route::post('confirmer', 'confirmer')->name('confirmer');
            Route::post('perte', 'perte')->name('perte');
        });

    Route::get('/', [InvitationEcoleController::class, 'index'])->name('index');
    Route::post('/', [InvitationEcoleController::class, 'store'])->name('store');
    Route::post('/{invitation}/annuler', [InvitationEcoleController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationEcoleController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

Route::view('/relais', 'relais')
    ->middleware(['auth', 'verified', 'role:relais'])
    ->name('relais');
