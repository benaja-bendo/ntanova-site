<?php

declare(strict_types=1);

use App\Http\Controllers\Web\AccueilController;
use App\Http\Controllers\Web\EcoleController;
use App\Http\Controllers\Web\LienCourtController;
use Illuminate\Support\Facades\Route;

// Pages publiques. Leurs adresses finissent par « / » (voir App\Routing\BarreFinale).

Route::get('/', AccueilController::class)->name('accueil');

Route::prefix('ecoles')->name('ecoles.')->group(function (): void {
    Route::get('/', [EcoleController::class, 'index'])->name('index');
    Route::get('/{numero}', LienCourtController::class)->name('lien-court');
    Route::get('/{slug}-{numero}', [EcoleController::class, 'show'])->name('show')->where('slug', '[a-z0-9-]+');
});

// Les pages de texte de confiance (PageDeTexte.astro) : du texte, sans données ni script.
Route::view('/mentions-legales', 'pages.mentions-legales')->name('mentions-legales');
