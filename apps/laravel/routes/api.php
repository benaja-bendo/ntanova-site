<?php

use App\Http\Controllers\Api\V1\LireFiche;
use Illuminate\Support\Facades\Route;

Route::get('/ecoles/{numero}', LireFiche::class)->where('numero', '[0-9]{6}');
