<?php

use App\Http\Controllers\Editorial\DirectionController;
use App\Http\Controllers\Editorial\DonneesController;
use App\Http\Controllers\Editorial\ExemplesController;
use App\Http\Controllers\Editorial\OrientationController;
use Illuminate\Support\Facades\Route;

Route::get('/guide-relais', [ExemplesController::class, 'guide'])->name('guide');
Route::get('/demo/fiche-ecole', [ExemplesController::class, 'demo'])->name('demo');
Route::get('/orienter', OrientationController::class)->name('orienter');
Route::get('/pour-les-ecoles', [DirectionController::class, 'index'])->name('directions');
Route::get('/pour-les-ecoles/outils', [DirectionController::class, 'outils'])->name('directions.outils');
Route::get('/donnees', DonneesController::class)->name('donnees');
Route::view('/methode', 'editorial.methode')->name('methode');
Route::view('/a-propos', 'editorial.a-propos')->name('a-propos');
Route::view('/confidentialite', 'editorial.confidentialite')->name('confidentialite');
Route::view('/mentions-legales', 'editorial.mentions-legales')->name('mentions-legales');
