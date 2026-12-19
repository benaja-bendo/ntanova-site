<?php

use App\Http\Controllers\ConnexionEspaceController;
use App\Http\Controllers\DeconnexionEspaceController;
use App\Http\Controllers\Ecole\EspaceController;
use Illuminate\Support\Facades\Route;

Route::group(array_filter(['domain' => config('espaces.hotes.site')]), __DIR__.'/site.php');
Route::group(array_filter(['domain' => config('espaces.hotes.ecole')]), __DIR__.'/ecole.php');

if (config('espaces.hotes')) {
    Route::domain(config('espaces.hotes.site'))->get('/connexion/autoriser', [ConnexionEspaceController::class, 'autoriser'])
        ->middleware(['auth', 'verified', 'throttle:90,1'])->name('connexion.autoriser');
    foreach (['ecole', 'relais'] as $espace) {
        Route::domain(config('espaces.hotes.'.$espace))->post('/deconnexion', DeconnexionEspaceController::class)
            ->middleware('auth')->name($espace.'.deconnexion');
        Route::domain(config('espaces.hotes.'.$espace))->get('/connexion/retour', [ConnexionEspaceController::class, 'retour'])
            ->middleware('throttle:90,1')->name($espace.'.retour');
    }
    Route::domain(config('espaces.hotes.ecole'))->group(function () {
        Route::get('/', [EspaceController::class, 'entree'])->middleware(['auth', 'verified'])->name('ecole.entree');
    });
    Route::domain(config('espaces.hotes.relais'))->group(function () {
        Route::view('/', 'espaces.entree', ['titre' => 'Espace relais', 'espace' => 'relais'])->middleware(['auth', 'verified', 'role:relais'])->name('relais');
    });
}
