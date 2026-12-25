<?php

use App\Http\Controllers\CustomerDownPaymentController;
use Illuminate\Support\Facades\Route;

// Uang muka pelanggan (#2096) dan pemakaiannya untuk faktur (#2097). URL publik memakai ULID (`{customerDownPayment}`).
Route::middleware('permission:customer_down_payment,true')->group(function () {
    Route::get('customer-down-payments', [CustomerDownPaymentController::class, 'index']);
    Route::get('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'show']);
    Route::get('customer-down-payments/{customerDownPayment}/eligible-invoices', [CustomerDownPaymentController::class, 'eligibleInvoices']);

    Route::post('customer-down-payments', [CustomerDownPaymentController::class, 'store'])
        ->middleware('permission:customer_down_payment.create,true');

    Route::middleware('permission:customer_down_payment.edit,true')->group(function () {
        Route::put('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'update']);
        Route::post('customer-down-payments/{customerDownPayment}/confirm', [CustomerDownPaymentController::class, 'confirm']);
        Route::post('customer-down-payments/{customerDownPayment}/void', [CustomerDownPaymentController::class, 'void']);
        Route::post('customer-down-payments/{customerDownPayment}/allocations', [CustomerDownPaymentController::class, 'storeAllocation']);
        // Alokasi milik uang muka lain tidak ditemukan (404), termasuk milik perusahaan lain.
        Route::post('customer-down-payments/{customerDownPayment}/allocations/{allocation}/reverse', [CustomerDownPaymentController::class, 'reverseAllocation'])
            ->scopeBindings();
    });

    Route::delete('customer-down-payments/{customerDownPayment}', [CustomerDownPaymentController::class, 'destroy'])
        ->middleware('permission:customer_down_payment.delete,true');
});
