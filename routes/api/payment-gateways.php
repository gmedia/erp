<?php

use App\Http\Controllers\PaymentGateway\PaymentIntentController;
use Illuminate\Support\Facades\Route;

// Instruksi pembayaran online (T5B-PG-PR5, #1210). Parameter rute memakai ULID (route key `ulid`).
// Endpoint callback penyedia (tanpa auth) didaftarkan terpisah di routes/api.php.
Route::middleware('permission:payment_intent,true')->group(function () {
    Route::get('payment-intents', [PaymentIntentController::class, 'index']);

    Route::get('payment-intents/{paymentIntent}', [PaymentIntentController::class, 'show']);

    Route::post('payment-intents', [PaymentIntentController::class, 'store'])
        ->middleware('permission:payment_intent.create,true');

    Route::post('payment-intents/{paymentIntent}/cancel', [PaymentIntentController::class, 'cancel'])
        ->middleware('permission:payment_intent.cancel,true');

    Route::post('payment-intents/{paymentIntent}/inquire', [PaymentIntentController::class, 'inquire'])
        ->middleware('permission:payment_intent.inquire,true');

    Route::post('payment-intents/{paymentIntent}/replay', [PaymentIntentController::class, 'replayLatePeriod'])
        ->middleware('permission:payment_intent.replay,true');
});
