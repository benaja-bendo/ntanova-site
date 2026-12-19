<?php

use App\Http\Controllers\Admin\InvitationController as InvitationAdministrationController;
use App\Http\Controllers\Ecole\InvitationController as InvitationEcoleController;
use App\Http\Controllers\InvitationRecueController;
use App\Http\Controllers\MonCompteController;
use App\Models\SchoolInvitation;
use Illuminate\Support\Facades\Route;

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

Route::view('/admin', 'admin')
    ->middleware(['auth', 'verified', 'administration'])
    ->name('admin');

Route::middleware(['auth', 'verified', 'administration'])->prefix('admin/invitations')->name('admin.invitations.')->group(function () {
    Route::get('/', [InvitationAdministrationController::class, 'index'])->name('index');
    Route::post('/', [InvitationAdministrationController::class, 'store'])->name('store');
    Route::post('/{invitation}/annuler', [InvitationAdministrationController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationAdministrationController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

Route::middleware(['auth', 'verified', 'can:viewAny,'.SchoolInvitation::class])->prefix('mon-ecole/invitations')->name('ecole.invitations.')->group(function () {
    Route::get('/', [InvitationEcoleController::class, 'index'])->name('index');
    Route::post('/', [InvitationEcoleController::class, 'store'])->name('store');
    Route::post('/{invitation}/annuler', [InvitationEcoleController::class, 'annuler'])->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationEcoleController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

Route::view('/relais', 'relais')
    ->middleware(['auth', 'verified', 'role:relais'])
    ->name('relais');
