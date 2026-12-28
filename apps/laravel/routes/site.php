<?php

use App\Http\Controllers\AccesEspaceController;
use App\Http\Controllers\Admin\BlocsController;
use App\Http\Controllers\Admin\GroupeController;
use App\Http\Controllers\Admin\InvitationController as InvitationAdministrationController;
use App\Http\Controllers\Admin\PublicationController;
use App\Http\Controllers\Admin\RelectureController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\TableauController;
use App\Http\Controllers\AnciennesEntreesController;
use App\Http\Controllers\AppareilSecoursController;
use App\Http\Controllers\ConnexionGoogleController;
use App\Http\Controllers\DialogueController;
use App\Http\Controllers\FermetureCompteController;
use App\Http\Controllers\InvitationRecueController;
use App\Http\Controllers\MonCompteController;
use App\Http\Controllers\NavigationCompteController;
use App\Http\Middleware\ReponsePublique;
use Illuminate\Support\Facades\Route;

if (config('espaces.hotes')) {
    Route::get('/mon-ecole', [AnciennesEntreesController::class, 'ecole']);
    Route::get('/relais', [AnciennesEntreesController::class, 'relais']);
    Route::get('/compte', [AnciennesEntreesController::class, 'compte']);
    Route::get('/acces/{espace}', AccesEspaceController::class)->whereIn('espace', ['ecole', 'relais'])
        ->middleware(['auth', 'verified'])->name('acces.espace');
}
if (config('espaces.simulation')) {
    Route::view('/simulation/courrier', 'espaces.courrier')->name('simulation.courrier');
}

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

Route::middleware(['auth', 'verified'])->controller(DialogueController::class)
    ->where(['numero' => '[1-9][0-9]{5}'])->group(function () {
        Route::get('/ecoles/{numero}/poser-une-question', 'ecrire')->name('dialogue.ecrire');
        Route::post('/ecoles/{numero}/poser-une-question', 'envoyer')
            ->middleware('throttle:5,1,questions-ecole')->name('dialogue.envoyer');
    });

Route::withoutMiddleware('web')->middleware(ReponsePublique::class)->group(__DIR__.'/public.php');

require __DIR__.'/contributions.php';

// Un compte qui n'a pas encore confirmé sa première adresse peut confirmer la nouvelle.
Route::get('/mon-compte/adresse/{reference}', [MonCompteController::class, 'confirmerAdresse'])
    ->where('reference', '[A-Za-z0-9]{48}')->middleware(['auth', 'throttle:10,1'])->name('mon-compte.adresse.confirmer');

Route::middleware('auth')->controller(FermetureCompteController::class)->group(function () {
    Route::get('/mon-compte/fermer', 'preparer')->middleware('verified')->name('mon-compte.fermer');
    Route::post('/mon-compte/fermer', 'fermer')->middleware(['verified', 'throttle:10,1'])->name('mon-compte.fermer.confirmer');
    Route::get('/compte-ferme', 'ferme')->name('compte.ferme');
    Route::post('/compte-ferme/rouvrir', 'rouvrir')->middleware('throttle:10,1')->name('compte.rouvrir');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/mon-compte', [MonCompteController::class, 'show'])->name('mon-compte');
    Route::controller(NavigationCompteController::class)->prefix('/mon-compte')->name('mon-compte.')->group(function () {
        Route::get('/demandes', 'demandes')->name('demandes');
        Route::get('/espaces', 'espaces')->name('espaces');
        Route::get('/plus', 'plus')->name('plus');
    });
    Route::get('/mon-compte/profil', [MonCompteController::class, 'profil'])->name('mon-compte.profil');
    Route::post('/mon-compte/sessions/autres', [MonCompteController::class, 'fermerAutresSessions'])
        ->middleware('throttle:10,1')->name('mon-compte.sessions.fermer');

    Route::post('/mon-compte/invitations/{invitation}/accepter', [InvitationRecueController::class, 'accepter'])
        ->whereUuid('invitation')->name('mon-compte.invitations.accepter');
    Route::post('/mon-compte/invitations/{invitation}/refuser', [InvitationRecueController::class, 'refuser'])
        ->whereUuid('invitation')->name('mon-compte.invitations.refuser');
});

Route::middleware(['auth', 'verified', 'administration:relire'])->controller(RelectureController::class)->group(function () {
    Route::get('/admin/relecture', 'index')->name('admin.relecture');
    Route::post('/admin/relecture/{proposition}', 'agir')->middleware('retour.a-traiter')->whereUuid('proposition')->name('admin.relecture.agir');
});

Route::middleware(['auth', 'verified', 'administration:publier'])->controller(PublicationController::class)
    ->prefix('/admin/publication')->name('admin.publication.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/{proposition}/publier', 'publier')->middleware('retour.a-traiter')->whereUuid('proposition')->name('publier');
        Route::post('/{site}/retirer', 'retirer')->middleware('retour.a-traiter')->whereUuid('site')->name('retirer');
        Route::post('/{site}/reprendre', 'reprendre')->middleware('retour.a-traiter')->whereUuid('site')->name('reprendre');
    });

Route::get('/admin', TableauController::class)
    ->middleware(['auth', 'verified', 'administration'])
    ->name('admin');
Route::get('/admin/menu/{groupe}', GroupeController::class)->whereIn('groupe', ['relais', 'publications', 'acces', 'plus'])
    ->middleware(['auth', 'verified', 'administration'])->name('admin.groupe');
Route::get('/admin/blocs', BlocsController::class)->middleware(['auth', 'verified', 'administration'])->name('admin.blocs');

Route::middleware(['auth', 'verified', 'administration:acces'])->group(function () {
    Route::get('/admin/fonctions', [RoleController::class, 'index'])->name('admin.roles');
    Route::post('/admin/fonctions', [RoleController::class, 'modifier'])->middleware(['throttle:30,1', 'relire'])->name('admin.roles.modifier');
});

Route::middleware(['auth', 'verified', 'administration:acces'])->prefix('admin/invitations')->name('admin.invitations.')->group(function () {
    Route::get('/', [InvitationAdministrationController::class, 'index'])->name('index');
    Route::post('/', [InvitationAdministrationController::class, 'store'])->middleware('relire')->name('store');
    Route::post('/chercher', [InvitationAdministrationController::class, 'chercher'])->name('chercher');
    Route::post('/{invitation}/annuler', [InvitationAdministrationController::class, 'annuler'])->middleware('relire')->whereUuid('invitation')->name('annuler');
    Route::post('/{invitation}/renvoyer', [InvitationAdministrationController::class, 'renvoyer'])->whereUuid('invitation')->name('renvoyer');
});

require __DIR__.'/signalements.php';

require __DIR__.'/representation.php';

require __DIR__.'/gouvernance.php';

require __DIR__.'/equipe.php';

require __DIR__.'/relais.php';

require __DIR__.'/accords.php';

require __DIR__.'/assistance.php';

require __DIR__.'/scolarite.php';

require __DIR__.'/enseignement.php';

require __DIR__.'/archives.php';

require __DIR__.'/famille.php';

require __DIR__.'/dialogue.php';

require __DIR__.'/formations.php';

require __DIR__.'/rubriques.php';

require __DIR__.'/operations.php';
