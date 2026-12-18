<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\EcoleController;
use Illuminate\Support\Facades\Route;

Route::get('/ecoles/{numero}', [EcoleController::class, 'show'])->name('api.ecoles.show');
