<?php

use App\Http\Controllers\Web\Annuaire;
use Illuminate\Support\Facades\Route;

Route::get('/', [Annuaire::class, 'index']);
Route::get('/ecoles', [Annuaire::class, 'index']);
Route::get('/ecoles/{numero}', [Annuaire::class, 'lienCourt'])->where('numero', '[0-9]{6}');
Route::get('/ecoles/{slug}-{numero}', [Annuaire::class, 'fiche'])
    ->where(['slug' => '[a-z0-9-]+', 'numero' => '[0-9]{6}']);
