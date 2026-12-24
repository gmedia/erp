<?php

use App\Http\Controllers\Api\TwoFactorController;
use Illuminate\Support\Facades\Route;

// Own account only, so no permission. The limiter also caps guesses at the current password.
Route::prefix('two-factor')->middleware('throttle:10,1')->group(function () {
    Route::post('/', [TwoFactorController::class, 'store']);
    Route::post('confirm', [TwoFactorController::class, 'confirm']);
    Route::delete('/', [TwoFactorController::class, 'destroy']);
    Route::post('recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
    Route::put('recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes']);
});
