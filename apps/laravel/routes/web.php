<?php

use Illuminate\Support\Facades\Route;

Route::group(array_filter(['domain' => config('espaces.hotes.site')]), __DIR__.'/site.php');
Route::group(array_filter(['domain' => config('espaces.hotes.ecole')]), __DIR__.'/ecole.php');

if (config('espaces.hotes')) {
    Route::domain(config('espaces.hotes.ecole'))->group(function () {
        Route::view('/', 'espaces.entree', ['titre' => 'Mon école', 'espace' => 'ecole'])->name('ecole.entree');
    });
    Route::domain(config('espaces.hotes.relais'))->group(function () {
        Route::view('/', 'espaces.entree', ['titre' => 'Espace relais', 'espace' => 'relais'])->name('relais');
    });
}
