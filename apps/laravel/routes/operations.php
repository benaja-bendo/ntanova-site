<?php

use App\Actions\Ecoles\FusionnerBrouillons;
use App\Http\Controllers\Admin\CatalogueController;
use App\Http\Controllers\Admin\DeplacementController;
use App\Http\Controllers\Admin\FusionController;
use App\Http\Controllers\Admin\HistoriqueController;
use App\Http\Controllers\Admin\InterventionController;
use App\Http\Controllers\Admin\OptionsEcoleController;
use App\Http\Controllers\Admin\OuiController;
use App\Http\Controllers\Admin\PaieRelaisController;
use App\Http\Controllers\Admin\PhotoEnLigneController;
use App\Http\Controllers\Admin\PublicationBrouillonController;
use App\Http\Controllers\Admin\RelireController;
use App\Http\Controllers\Admin\TraficController;
use App\Http\Controllers\Admin\UtilisateursController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/admin/trafic', TraficController::class)
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->name('admin.trafic.index');

Route::get('/admin/historique', [HistoriqueController::class, 'index'])
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->name('admin.historique');
Route::post('/admin/historique', [HistoriqueController::class, 'chercher'])
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->name('admin.historique.chercher');

Route::middleware(['auth', 'verified', 'administration:decider', 'throttle:60,1'])->group(function () {
    Route::prefix('/admin/paie')->name('admin.paie.')->controller(PaieRelaisController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/gains', 'ajouterGain')->name('gains.ajouter');
        Route::post('/gains/{credit}/annuler', 'annulerGain')->whereUuid('credit')->name('gains.annuler');
        Route::post('/versements', 'verser')->name('versements.enregistrer');
        Route::post('/versements/{transfert}/annuler', 'annulerVersement')->whereUuid('transfert')->name('versements.annuler');
    });

    Route::prefix('/admin/catalogue')->name('admin.catalogue.')->controller(CatalogueController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/ajouter', 'ajouter')->name('ajouter');
        Route::post('/', 'creer')->middleware('retour.a-traiter')->name('creer');
        // L'adresse d'une fiche rangée avec une autre mène à celle qui reste.
        Route::get('/sites/{site}', 'site')->whereUuid('site')->name('site')->missing(function (Request $request): RedirectResponse {
            $suite = $request->user()?->peutEnInterne('decider') ? FusionnerBrouillons::suite((string) $request->route('site')) : null;
            abort_if($suite === null, 404);

            return to_route('admin.catalogue.site', $suite)->with('status', 'Cette fiche a été rangée avec celle-ci.');
        });
    });

    // Une zone cachée sur une photo en ligne : décider et publier, vérifiés aussi par l'action.
    Route::prefix('/admin/catalogue/sites/{site}/photos/{media}')->whereUuid(['site', 'media'])->controller(PhotoEnLigneController::class)->group(function () {
        Route::post('/cacher', 'cacher')->middleware('relire')->name('admin.catalogue.photo.cacher');
        Route::get('/cachee', 'apercu')->name('admin.catalogue.photo.cachee');
    });

    // Décider ne suffit pas : le contrôleur et l'action demandent aussi le droit de publier.
    Route::prefix('/admin/catalogue/sites/{site}/deplacer')->whereUuid('site')->middleware('relire')->name('admin.catalogue.deplacer')->controller(DeplacementController::class)->group(function () {
        Route::post('/', 'deplacer');
        Route::post('/annuler', 'annuler')->name('.annuler');
    });

    Route::prefix('/admin/catalogue/sites/{site}')->whereUuid('site')->controller(FusionController::class)->group(function () {
        Route::get('/photos/{media}', 'photo')->whereUuid('media')->name('admin.catalogue.photo');
        Route::middleware('relire')->prefix('/fusionner')->name('admin.catalogue.fusionner')->group(function () {
            // Avant le contrôleur : la fiche rangée ne se trouve plus. Sans les deux droits, rien ne se dit.
            Route::post('/', 'fusionner')->missing(function (Request $request): RedirectResponse {
                abort_unless($request->user()?->peutEnInterne('decider') && $request->user()->peutEnInterne('publier'), 404);

                return FusionController::dejaRangee((string) $request->route('site'));
            });
            Route::post('/annuler', 'annuler')->name('.annuler');
        });
    });

    Route::prefix('/admin/catalogue/sites/{site}/oui')->whereUuid('site')->name('admin.catalogue.oui.')->controller(OuiController::class)->group(function () {
        Route::post('/', 'noter')->name('noter');
        Route::post('/{oui}/annuler', 'annuler')->whereUuid('oui')->name('annuler');
    });

    Route::post('/admin/catalogue/sites/{site}/options', [OptionsEcoleController::class, 'enregistrer'])
        ->whereUuid('site')->name('admin.catalogue.options');

    Route::post('/admin/catalogue/sites/{site}/intervenir', [InterventionController::class, 'ouvrir'])
        ->whereUuid('site')->name('admin.catalogue.intervenir');
});

Route::post('/admin/intervention/quitter', [InterventionController::class, 'quitter'])
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->name('admin.intervention.quitter');

Route::middleware(['auth', 'verified', 'administration', 'throttle:60,1'])
    ->prefix('/admin/catalogue/sites/{site}/publier')->whereUuid('site')
    ->name('admin.catalogue.publier.')->controller(PublicationBrouillonController::class)->group(function () {
        Route::get('/', 'voir')->middleware('administration:relire')->name('voir');
        Route::post('/preparer', 'preparer')->middleware(['administration:relire', 'retour.a-traiter'])->name('preparer');
        Route::post('/{proposition}/envoyer', 'envoyer')->whereUuid('proposition')->middleware(['administration:relire', 'retour.a-traiter'])->name('envoyer');
        Route::post('/{proposition}/decider', 'decider')->whereUuid('proposition')->middleware(['administration:publier', 'retour.a-traiter'])->name('decider');
        Route::post('/{proposition}/constater', 'constater')->middleware('retour.a-traiter')->whereUuid('proposition')->name('constater');
    });

Route::middleware(['auth', 'verified', 'administration:acces', 'throttle:60,1'])
    ->prefix('/admin/utilisateurs')->name('admin.utilisateurs.')->controller(UtilisateursController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'chercher')->name('chercher');
        Route::get('/{compte}', 'voir')->whereUuid('compte')->name('voir');
        Route::post('/{compte}/dialogue', 'basculerDialogue')->middleware('relire')->whereUuid('compte')->name('dialogue');
    });

// La page que l'on lit avant un geste difficile à rattraper. Chacun n'y lit que sa propre relecture : le droit du geste, lui, se vérifie quand on le confirme.
Route::get('/admin/acces/relire/{cle}', RelireController::class)
    ->middleware(['auth', 'verified', 'administration', 'throttle:60,1'])->where('cle', '[A-Za-z0-9]{24}')->name('admin.relire');
