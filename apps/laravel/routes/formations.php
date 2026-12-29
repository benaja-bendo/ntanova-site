<?php

use App\Http\Controllers\Admin\FormationsController;
use App\Http\Controllers\FormationController;
use App\Models\ProgramProposal;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\Route;

$cible = '/preparer/{operation}/{formation?}/{groupe?}';
$contraintes = ['operation' => implode('|', array_keys(ProgramProposal::OPERATIONS)), 'groupe' => '[a-z0-9_-]{1,80}'];

Route::middleware(['auth', 'verified', 'administration', 'throttle:90,1,admin-formations'])
    ->prefix('/admin/formations')->name('admin.formations.')->group(function () use ($cible, $contraintes) {
        Route::get('/', [FormationsController::class, 'index'])->name('index');
        Route::prefix('/sites/{site}')->whereUuid('site')->group(function () use ($cible, $contraintes) {
            Route::middleware('administration:relire')->controller(FormationController::class)->group(function () use ($cible, $contraintes) {
                Route::get('/', 'site')->name('site');
                Route::match(['get', 'post'], $cible, 'preparer')->middleware('retour.a-traiter')->whereUuid('formation')->where($contraintes)->name('preparer');
                Route::match(['get', 'post'], '/demandes/{demande}', 'preparer')->middleware('retour.a-traiter')->whereUuid('demande')->name('completer');
                Route::post('/suivi/{proposition}', 'agir')->middleware('retour.a-traiter')->whereUuid('proposition')->name('agir');
            });
            Route::post('/envoi-ecole', [FormationsController::class, 'envoyerEcole'])
                ->middleware(['administration:relire', 'retour.a-traiter'])->name('envoyer-ecole');
            Route::post('/publication/{proposition}', [FormationsController::class, 'publier'])
                ->middleware(['administration:publier', 'retour.a-traiter'])->whereUuid('proposition')->name('publier');
            Route::post('/publication-fondateur', [FormationsController::class, 'publierFondateur'])
                ->middleware(['administration:publier_sans_compte', 'retour.a-traiter'])->name('publier-fondateur');
        });
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-formations'])
    ->prefix(AdressesEcole::prefixe().'/{numero}/page-publique/formations')->where(['numero' => '[1-9][0-9]{5}'])
    ->controller(FormationController::class)->group(function () use ($cible, $contraintes) {
        Route::get('/', 'site')->name('ecole.page.formations');
        Route::match(['get', 'post'], $cible, 'preparer')->whereUuid('formation')->where($contraintes)->name('ecole.page.formations.preparer');
        Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('ecole.page.formations.agir');
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-formations'])
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/formations')->whereUuid(['mandat', 'site'])
    ->controller(FormationController::class)->name('ecole.formations.')->group(function () use ($cible, $contraintes) {
        Route::get('/', 'site')->name('site');
        Route::match(['get', 'post'], $cible, 'preparer')->whereUuid('formation')->where($contraintes)->name('preparer');
        Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
    });
