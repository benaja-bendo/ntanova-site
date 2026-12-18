<?php

declare(strict_types=1);

use App\Http\Controllers\Web\EcoleController;
use App\Http\Controllers\Web\LienCourtController;
use Illuminate\Support\Facades\Route;

// Pages publiques. Leurs adresses finissent par « / » (voir App\Routing\BarreFinale).

// Provisoire : l'accueil sera porté avec sa propre page.
Route::get('/', [EcoleController::class, 'index'])->name('accueil');

Route::prefix('ecoles')->name('ecoles.')->group(function (): void {
    Route::get('/', [EcoleController::class, 'index'])->name('index');
    Route::get('/{numero}', LienCourtController::class)->name('lien-court');
    Route::get('/{slug}-{numero}', [EcoleController::class, 'show'])->name('show')->where('slug', '[a-z0-9-]+');
});
