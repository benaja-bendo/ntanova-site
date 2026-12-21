<?php

use App\Http\Controllers\Admin\RubriquesController;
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
            Route::middleware('administration:relire')->controller(RubriqueController::class)->group(function () use ($rubriques) {
                Route::get('/{rubrique}', 'site')->where($rubriques)->name('site');
                Route::post('/{rubrique}/enregistrer', 'enregistrer')->where($rubriques)->name('enregistrer');
                Route::post('/{rubrique}/retirer', 'retirer')->where($rubriques)->name('retirer');
                Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
            });
            Route::post('/publication/{proposition}', [RubriquesController::class, 'publier'])
                ->middleware('administration:publier')->whereUuid('proposition')->name('publier');
        });
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}/rubriques')->whereUuid(['mandat', 'site'])
    ->controller(RubriqueController::class)->name('ecole.rubriques.')->group(function () use ($rubriques) {
        Route::get('/apercu/{proposition}', 'apercu')->whereUuid('proposition')->name('apercu');
        Route::get('/{rubrique}', 'site')->where($rubriques)->name('site');
        Route::post('/{rubrique}/enregistrer', 'enregistrer')->where($rubriques)->name('enregistrer');
        Route::post('/{rubrique}/retirer', 'retirer')->where($rubriques)->name('retirer');
        Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
    });
