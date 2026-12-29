<?php

use App\Http\Controllers\ConnexionEspaceController;
use App\Http\Controllers\DeconnexionEspaceController;
use App\Http\Controllers\Ecole\EspaceController;
use App\Http\Controllers\Relais\ApplicationController;
use Illuminate\Support\Facades\Route;

Route::group(array_filter(['domain' => config('espaces.hotes.site')]), __DIR__.'/site.php');
Route::group(array_filter(['domain' => config('espaces.hotes.ecole')]), __DIR__.'/ecole.php');

if (config('espaces.hotes')) {
    Route::domain(config('espaces.hotes.site'))->get('/connexion/autoriser', [ConnexionEspaceController::class, 'autoriser'])
        ->middleware(['auth', 'verified', 'throttle:90,1,connexion-espaces'])->name('connexion.autoriser');
    Route::domain(config('espaces.hotes.site'))->get('/connexion/espace-ecole', [ConnexionEspaceController::class, 'espaceEcole'])
        ->middleware('throttle:90,1,connexion-espaces')->name('connexion.espace-ecole');
    foreach (['ecole', 'relais'] as $espace) {
        Route::domain(config('espaces.hotes.'.$espace))->post('/deconnexion', DeconnexionEspaceController::class)
            ->middleware('auth')->name($espace.'.deconnexion');
        Route::domain(config('espaces.hotes.'.$espace))->get('/connexion/retour', [ConnexionEspaceController::class, 'retour'])
            ->middleware('throttle:90,1,connexion-espaces')->name($espace.'.retour');
    }
    Route::domain(config('espaces.hotes.ecole'))->group(function () {
        Route::get('/bienvenue', [EspaceController::class, 'portail'])->name('ecole.bienvenue');
        Route::get('/connexion', fn () => to_route('ecole.entree'))->middleware(['auth', 'verified'])->name('ecole.connexion');
        Route::get('/', [EspaceController::class, 'entree'])->middleware(['auth', 'verified'])->name('ecole.entree');
    });
    Route::domain(config('espaces.hotes.relais'))->group(function () {
        // Aucune ouverture de session ici, même si un autre compte s'est connecté entre-temps.
        Route::get('/fermeture/{avis}', [ApplicationController::class, 'verrouiller'])
            ->whereUuid('avis')->withoutMiddleware('web')->name('relais.verrou');
        Route::middleware(['auth', 'verified', 'role:relais'])->group(function () {
            Route::get('/', ApplicationController::class)->name('relais');
            Route::get('/{parcours}', ApplicationController::class)
                ->where('parcours', '(?:ajouter|fiches|contact|compte|premiers-pas|aide)(?:/[a-zA-Z0-9_-]+)?')->name('relais.parcours');
            Route::get('/compte-personnel', fn () => to_route('mon-compte'))->name('relais.compte');
            Route::get('/annuaire/ecoles/{numero}', fn (string $numero) => redirect(rtrim(route('accueil'), '/').'/ecoles/'.$numero.'/'))
                ->where('numero', '[a-z0-9-]+')->name('relais.annuaire');
            Route::get('/ouvrir', fn () => to_route('relais'))->name('relais.ouvrir');
        });
        require __DIR__.'/terrain.php';
    });
}
