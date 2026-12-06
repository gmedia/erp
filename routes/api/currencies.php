<?php

use App\Http\Controllers\CurrencyController;
use Illuminate\Support\Facades\Route;

// Master mata uang FX (T2A-PR2, #1004). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:currency,true')->group(function () {
    Route::get('currencies', [CurrencyController::class, 'index']);

    Route::get('currencies/{currency}', [CurrencyController::class, 'show']);

    Route::put('currencies/{currency}', [CurrencyController::class, 'update'])
        ->middleware('permission:currency.edit,true');
});
