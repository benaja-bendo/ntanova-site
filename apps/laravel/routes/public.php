<?php

use App\Http\Controllers\AccueilController;
use App\Http\Controllers\AncienAnnuaireController;
use App\Http\Controllers\AnnuaireController;
use App\Http\Controllers\CarteController;
use App\Http\Controllers\FicheController;
use App\Http\Controllers\LieuController;
use App\Http\Controllers\MediaPublicController;
use App\Http\Controllers\MesureTraficController;
use App\Http\Controllers\PartageController;
use App\Http\Controllers\ReferencementController;
use Illuminate\Support\Facades\Route;

Route::post('/mesure', MesureTraficController::class)
    ->middleware('throttle:60,1,mesure-trafic')
    ->name('mesure');

Route::controller(ReferencementController::class)->group(function () {
    Route::get('/robots.txt', 'robots');
    Route::get('/sitemap.xml', 'plan');
    Route::get('/llms.txt', 'reperes');
    Route::get('/.well-known/security.txt', 'securite');
});
Route::controller(PartageController::class)->prefix('partage')->where(['numero' => '[1-9][0-9]{5}', 'slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/ntanova.png', 'image');
    Route::get('/ecoles/{slug}-{numero}.png', 'image');
    Route::get('/photos/{numero}/{code}.jpg', 'photo')->where('code', '[a-z0-9-]{1,80}')->name('partage.photo');
    Route::get('/qr/{numero}.svg', 'qr');
    Route::get('/affiche/{numero}', 'affiche');
});

Route::get('/carte/ecoles.geojson', [CarteController::class, 'ecoles']);
Route::get('/carte/{fichier}', [CarteController::class, 'fond'])->whereIn('fichier', ['style.json', 'zones.geojson', 'congo.pmtiles']);
Route::get('/suggestions.json', [AccueilController::class, 'suggestions'])->name('accueil.suggestions');
Route::get('/recherche.json', [CarteController::class, 'index']);
Route::get('/villes.json', [AccueilController::class, 'villes'])->name('accueil.villes');
Route::get('/', AccueilController::class)->name('accueil');
Route::get('/villes', [LieuController::class, 'villes'])->name('villes');
Route::controller(AncienAnnuaireController::class)->group(function () {
    foreach (['recherche', 'autour-de-moi', 'carte', 'formations'] as $ancien) {
        Route::get('/'.$ancien, 'index');
    }
    Route::get('/formations/{facette}/{valeur}', 'formation')->where('valeur', '[a-zA-Z0-9_-]+');
    Route::get('/cartes/congo/{ville}/{secteur}/{coin?}', 'carte')->where(['ville' => '[a-z0-9-]+', 'secteur' => '[a-z0-9-]+']);
    Route::get('/ecoles/{slug}-{numero}/photos', 'photos')->where(['slug' => '[a-z0-9-]+', 'numero' => '[1-9][0-9]{5}']);
});
Route::get('/ecoles', [AnnuaireController::class, 'index'])->name('annuaire');

Route::controller(FicheController::class)->prefix('ecoles')->name('annuaire.')->group(function () {
    Route::get('/{numero}', 'lienCourt')->where('numero', '[1-9][0-9]{5}')->name('numero');
    Route::get('/{slug}-{numero}', 'fiche')->where(['slug' => '[a-z0-9-]+', 'numero' => '[1-9][0-9]{5}'])->name('fiche');
});
Route::get('/ecoles/{chemin}', [LieuController::class, 'voir'])->where('chemin', '[a-z0-9-]+(?:/[a-z0-9-]+){0,6}')->name('lieu');

Route::get('/photos/{id}.webp', [MediaPublicController::class, 'ancienne'])->whereUuid('id');
Route::get('/photos/vignettes/{id}-{format}.webp', [MediaPublicController::class, 'ancienne'])->whereUuid('id')->whereIn('format', ['large', 'carree']);
Route::get('/medias/{id}-{format}.webp', [MediaPublicController::class, 'ancienne'])->whereUuid('id')->whereIn('format', ['vignette', 'carree', 'couverture', 'logo', 'grande']);
Route::get('/medias/{numero}/{code}/{taille}.webp', MediaPublicController::class)
    ->where(['numero' => '[1-9][0-9]{5}', 'code' => '[a-z0-9-]{1,80}', 'taille' => 'apercu|grand|vignette'])->name('annuaire.media');

require __DIR__.'/editorial.php';
