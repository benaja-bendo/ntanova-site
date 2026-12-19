<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::view('/mon-compte', 'mon-compte')
    ->middleware(['auth', 'verified'])
    ->name('mon-compte');
