<?php

use App\Http\Controllers\ExchangeRateController;
use Illuminate\Support\Facades\Route;

// Kurs bertanggal efektif FX (T2A-PR2, #1004). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:exchange_rate,true')->group(function () {
    // Wajib sebelum `exchange-rates/{exchange_rate}` agar "resolve" tidak dianggap ULID.
    Route::get('exchange-rates/resolve', [ExchangeRateController::class, 'resolve']);

    Route::get('exchange-rates', [ExchangeRateController::class, 'index']);

    Route::get('exchange-rates/{exchange_rate}', [ExchangeRateController::class, 'show']);

    Route::post('exchange-rates', [ExchangeRateController::class, 'store'])
        ->middleware('permission:exchange_rate.create,true');

    Route::put('exchange-rates/{exchange_rate}', [ExchangeRateController::class, 'update'])
        ->middleware('permission:exchange_rate.edit,true');

    Route::delete('exchange-rates/{exchange_rate}', [ExchangeRateController::class, 'destroy'])
        ->middleware('permission:exchange_rate.delete,true');
});
