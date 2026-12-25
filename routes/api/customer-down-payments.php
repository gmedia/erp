<?php

use App\Http\Controllers\CustomerDownPaymentController;
use Illuminate\Support\Facades\Route;

// Uang muka pelanggan (#2096). URL publik memakai ULID (`{customerDownPayment}`).
Route::middleware('permission:customer_down_payment,true')->group(function () {
    Route::get('customer-down-payments', [CustomerDownPaymentController::class, 'index']);
    Route::get('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'show']);

    Route::post('customer-down-payments', [CustomerDownPaymentController::class, 'store'])
        ->middleware('permission:customer_down_payment.create,true');

    Route::middleware('permission:customer_down_payment.edit,true')->group(function () {
        Route::put('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'update']);
        Route::post('customer-down-payments/{customerDownPayment}/confirm', [CustomerDownPaymentController::class, 'confirm']);
        Route::post('customer-down-payments/{customerDownPayment}/void', [CustomerDownPaymentController::class, 'void']);
    });

    Route::delete('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'destroy'])
        ->middleware('permission:customer_down_payment.delete,true');
});
