<?php

use App\Http\Controllers\SalesQuotationController;
use Illuminate\Support\Facades\Route;

// Penawaran penjualan (T1B-PR4). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:sales_quotation,true')->group(function () {
    Route::get('sales-quotations', [SalesQuotationController::class, 'index']);
    Route::get('sales-quotations/{sales_quotation}', [SalesQuotationController::class, 'show']);
    Route::get('sales-quotations/{sales_quotation}/pdf', [SalesQuotationController::class, 'pdf']);

    Route::post('sales-quotations', [SalesQuotationController::class, 'store'])
        ->middleware('permission:sales_quotation.create,true');
    Route::put('sales-quotations/{sales_quotation}', [SalesQuotationController::class, 'update'])
        ->middleware('permission:sales_quotation.edit,true');
    Route::delete('sales-quotations/{sales_quotation}', [SalesQuotationController::class, 'destroy'])
        ->middleware('permission:sales_quotation.delete,true');

    // Pembatas laju `document-email` dipakai bersama oleh penawaran, faktur, dan pesanan pembelian: 10 email/menit per pengguna.
    Route::post('sales-quotations/{sales_quotation}/send-email', [SalesQuotationController::class, 'sendEmail'])
        ->middleware(['permission:sales_quotation.edit,true', 'throttle:10,1,document-email']);

    Route::post('sales-quotations/{sales_quotation}/transition', [SalesQuotationController::class, 'transition'])
        ->middleware('permission:sales_quotation.edit,true');
    Route::post('sales-quotations/{sales_quotation}/approve', [SalesQuotationController::class, 'approve'])
        ->middleware('permission:sales_quotation.approve,true');

    Route::post('sales-quotations/{sales_quotation}/convert-to-order', [SalesQuotationController::class, 'convertToOrder'])
        ->middleware('permission:sales_quotation.convert,true');
});
