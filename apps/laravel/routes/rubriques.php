<?php

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Enums\PermissionEcole;
use App\Http\Controllers\Admin\RubriquesController;
use App\Http\Controllers\Ecole\MaPageController;
use App\Http\Controllers\Ecole\PageProposeeController;
use App\Http\Controllers\RubriqueController;
use App\Models\CampusSectionProposal;
use App\Support\AdressesEcole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$rubriques = ['rubrique' => implode('|', array_keys(CampusSectionProposal::RUBRIQUES))];
$slugs = ['slug' => CampusSectionProposal::patternSlugs()];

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
                    Route::post('/{rubrique}/enregistrer', 'enregistrer')->middleware('retour.a-traiter')->where($rubriques)->name('enregistrer');
                    Route::post('/{rubrique}/retirer', 'retirer')->middleware('retour.a-traiter')->where($rubriques)->name('retirer');
                    Route::post('/suivi/{proposition}', 'agir')->middleware('retour.a-traiter')->whereUuid('proposition')->name('agir');
                    Route::post('/photos/releve/{photo}', 'photoDuReleve')->middleware('retour.a-traiter')->whereUuid('photo')->name('photo-releve');
                    Route::post('/photos/masques/{proposition}', 'masques')->middleware('retour.a-traiter')->whereUuid('proposition')->name('masques');
                });
            });
            Route::post('/publication/{proposition}', [RubriquesController::class, 'publier'])
                ->middleware(['administration:publier', 'retour.a-traiter'])->whereUuid('proposition')->name('publier');
            Route::post('/publication-fondateur/{proposition}', [RubriquesController::class, 'publierFondateur'])
                ->middleware(['administration:publier_sans_compte', 'retour.a-traiter'])->whereUuid('proposition')->name('publier-fondateur');
        });
    });

Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->get(AdressesEcole::prefixe().'/{numero}/lieux', [MaPageController::class, 'lieuxDeMaPage'])->where('numero', '[1-9][0-9]{5}')->name('ecole.page.lieux');

// Adresses lisibles par numéro de site (`/mon-ecole/{numero}/page-publique/…` en mono-hôte, `/{numero}/page-publique/…` sur `ecole.ntanova.com`).
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->prefix(AdressesEcole::prefixe().'/{numero}/page-publique')->where(['numero' => '[1-9][0-9]{5}'])->group(function () use ($slugs) {
        Route::get('/', [MaPageController::class, 'hub'])->name('ecole.page.hub');
        Route::get('/apercu', [MaPageController::class, 'apercu'])->name('ecole.page.apercu');
        Route::get('/historique', [MaPageController::class, 'historique'])->name('ecole.page.historique');
        Route::post('/proposee/{proposition}', [PageProposeeController::class, 'repondre'])->whereUuid('proposition')->name('ecole.page.proposee.repondre');
        Route::get('/proposee/photos/{rubrique}', [PageProposeeController::class, 'photo'])->whereUuid('rubrique')->name('ecole.page.proposee.photo');
        Route::post('/retrait-urgent', [MaPageController::class, 'retraitUrgent'])->name('ecole.page.retrait-urgent');

        Route::controller(RubriqueController::class)->name('ecole.page.rubrique.')->group(function () use ($slugs) {
            Route::get('/apercu/{proposition}', 'apercu')->whereUuid('proposition')->name('apercu');
            Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
            Route::post('/{slug}/enregistrer', 'enregistrer')->where($slugs)->name('enregistrer');
            Route::post('/{slug}/retirer', 'retirer')->where($slugs)->name('retirer');
        });
        Route::get('/{slug}', [RubriqueController::class, 'site'])->where($slugs)->name('ecole.page.rubrique');
    });

// Compatibilité des anciennes adresses `/ma-page/…` vers `/page-publique/…`.
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->prefix(AdressesEcole::prefixe().'/{numero}/ma-page')->where(['numero' => '[1-9][0-9]{5}'])->group(function () {
        Route::get('/{suite?}', function (Request $request, ResoudreMandatSite $resolution, string $numero, string $suite = '') {
            $mandatSouhaite = $request->query('mandat');
            $resolution->pourPermission($request->user(), $numero, PermissionEcole::ProposerSite, is_string($mandatSouhaite) ? $mandatSouhaite : null);

            $cible = AdressesEcole::prefixe().'/'.$numero.'/page-publique'.($suite !== '' ? '/'.$suite : '');
            $qs = $request->getQueryString();

            return redirect($cible.($qs ? '?'.$qs : ''), 301);
        })->where('suite', '.*')->name('ecole.page.ancien-ma-page');
    });

// Compatibilité des anciennes adresses UUID (`mandats/{mandat}/sites/{site}/...`).
Route::domain(config('espaces.hotes.ecole'))->middleware(['auth', 'verified', 'throttle:90,1,ecole-rubriques'])
    ->prefix('/mon-ecole/mandats/{mandat}/sites/{site}')->whereUuid(['mandat', 'site'])->group(function () use ($rubriques) {
        Route::get('/ma-page', [MaPageController::class, 'hub'])->name('ecole.ma-page');
        Route::get('/ma-page/apercu', [MaPageController::class, 'apercu'])->name('ecole.ma-page.apercu');
        Route::get('/ma-page/historique', [MaPageController::class, 'historique'])->name('ecole.ma-page.historique');
        Route::post('/ma-page/retrait-urgent', [MaPageController::class, 'retraitUrgent'])->name('ecole.ma-page.retrait-urgent');
        Route::post('/ma-page/proposee/{proposition}', [PageProposeeController::class, 'repondre'])->whereUuid('proposition')->name('ecole.ma-page.proposee.repondre');
        Route::get('/ma-page/proposee/photos/{rubrique}', [PageProposeeController::class, 'photo'])->whereUuid('rubrique')->name('ecole.ma-page.proposee.photo');

        Route::prefix('/rubriques')->controller(RubriqueController::class)->name('ecole.rubriques.')->group(function () use ($rubriques) {
            Route::get('/apercu/{proposition}', 'apercu')->whereUuid('proposition')->name('apercu');
            Route::get('/{rubrique}', 'site')->where($rubriques)->name('site');
            Route::post('/{rubrique}/enregistrer', 'enregistrer')->where($rubriques)->name('enregistrer');
            Route::post('/{rubrique}/retirer', 'retirer')->where($rubriques)->name('retirer');
            Route::post('/suivi/{proposition}', 'agir')->whereUuid('proposition')->name('agir');
        });
    });
