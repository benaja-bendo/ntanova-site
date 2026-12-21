<?php

use App\Http\Controllers\Admin\RubriquesController;
use App\Http\Controllers\Ecole\MaPageController;
use App\Http\Controllers\RubriqueController;
use App\Models\CampusSectionProposal;
use Illuminate\Support\Facades\Route;

$rubriques = ['rubrique' => implode('|', array_keys(CampusSectionProposal::RUBRIQUES))];

Route::middleware(['auth', 'verified', 'administration', 'throttle:90,1,admin-rubriques'])
    ->prefix('/admin/rubriques')->name('admin.rubriques.')->group(function () use ($rubriques) {
        Route::get('/', [RubriquesController::class, 'index'])->name('index');
        Route::prefix('/sites/{site}')->whereUuid('site')->group(function () use ($rubriques) {
            Route::get('/apercu/{proposition}', [RubriqueController::class, 'apercu'])
                ->whereUuid('proposition')->name('apercu');
            Route::middleware('administration:relire')->group(function () use ($rubriques) {
                Route::get('/ma-page', [MaPageController::class, 'hub'])->name('ma-page');
                Route::get('/ma-page/apercu', [MaPageController::class, 'apercu'])->name('apercu-famille');
                Route::post('/ma-page/retrait-urgent', [MaPageController::class, 'retraitUrgent'])->name('retrait-urgent');
                Route::controller(RubriqueController::class)->group(function () use ($rubriques) {
                    Route::get('/{rubrique}', 'site')->where($rubriques)->name('site');
                    Route::post('/{rubrique}/enregistrer', 'enregistrer')->where($rubriques)->name('enregistrer');
                    Route::post('/{rubrique}/retirer', 'retirer')->where($rubriques)->name('retirer');
                    Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
                });
            });
            Route::post('/publication/{proposition}', [RubriquesController::class, 'publier'])
                ->middleware('administration:publier')->whereUuid('proposition')->name('publier');
        });
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}')->whereUuid(['mandat', 'site'])->group(function () use ($rubriques) {
        Route::get('/ma-page', [MaPageController::class, 'hub'])->name('ecole.ma-page');
        Route::get('/ma-page/apercu', [MaPageController::class, 'apercu'])->name('ecole.ma-page.apercu');
        Route::post('/ma-page/retrait-urgent', [MaPageController::class, 'retraitUrgent'])->name('ecole.ma-page.retrait-urgent');

        Route::prefix('/rubriques')->controller(RubriqueController::class)->name('ecole.rubriques.')->group(function () use ($rubriques) {
            Route::get('/apercu/{proposition}', 'apercu')->whereUuid('proposition')->name('apercu');
            Route::get('/{rubrique}', 'site')->where($rubriques)->name('site');
            Route::post('/{rubrique}/enregistrer', 'enregistrer')->where($rubriques)->name('enregistrer');
            Route::post('/{rubrique}/retirer', 'retirer')->where($rubriques)->name('retirer');
            Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
        });
    });
