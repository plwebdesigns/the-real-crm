<?php

use App\Http\Controllers\IntakeController;
use App\Http\Middleware\AuthenticateIntakeRequest;
use Illuminate\Support\Facades\Route;

Route::post('/intake/{endpoint}', IntakeController::class)
    ->middleware(['throttle:intake', AuthenticateIntakeRequest::class])
    ->name('intake.store');
