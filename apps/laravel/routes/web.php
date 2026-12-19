<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/mon-compte', 'mon-compte')
    ->middleware(['auth', 'verified'])
    ->name('mon-compte');

Route::view('/admin', 'admin')
    ->middleware(['auth', 'verified', 'administration'])
    ->name('admin');

Route::view('/relais', 'relais')
    ->middleware(['auth', 'verified', 'role:relais'])
    ->name('relais');
