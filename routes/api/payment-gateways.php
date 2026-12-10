<?php

use App\Http\Controllers\PaymentGateway\PaymentGatewayConfigController;
use App\Http\Controllers\PaymentGateway\PaymentIntentController;
use Illuminate\Support\Facades\Route;

// Konfigurasi payment gateway per perusahaan (T5B-PG-PR7, #1223). Parameter rute memakai ULID (route key `ulid`).
// Kanal aktif untuk dialog bayar faktur memakai izin penerbitan payment intent, bukan izin konfigurasi.
Route::get('payment-gateway-configs/available', [PaymentGatewayConfigController::class, 'available'])
    ->middleware('permission:payment_intent.create,true');

Route::middleware('permission:payment_gateway_config,true')->group(function () {
    Route::get('payment-gateway-configs', [PaymentGatewayConfigController::class, 'index']);

    Route::get('payment-gateway-configs/catalog', [PaymentGatewayConfigController::class, 'catalog']);

    Route::get('payment-gateway-configs/{paymentGatewayConfig}', [PaymentGatewayConfigController::class, 'show']);

    Route::post('payment-gateway-configs', [PaymentGatewayConfigController::class, 'store'])
        ->middleware('permission:payment_gateway_config.create,true');

    Route::put('payment-gateway-configs/{paymentGatewayConfig}', [PaymentGatewayConfigController::class, 'update'])
        ->middleware('permission:payment_gateway_config.edit,true');

    Route::delete('payment-gateway-configs/{paymentGatewayConfig}', [PaymentGatewayConfigController::class, 'destroy'])
        ->middleware('permission:payment_gateway_config.delete,true');
});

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
