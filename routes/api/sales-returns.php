<?php

use App\Http\Controllers\SalesReturnController;
use Illuminate\Support\Facades\Route;

// Retur penjualan O2C (T1B-PR8). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:sales_return,true')->group(function () {
    // Opsi baca-saja untuk form retur. Didaftarkan sebelum `{sales_return}` / `{delivery_order}`.
    Route::get('sales-returns/delivery-order-options', [SalesReturnController::class, 'deliveryOrderOptions']);
    Route::get('sales-returns/delivery-order-options/{delivery_order}/items', [SalesReturnController::class, 'deliveryOrderItemOptions']);

    Route::get('sales-returns', [SalesReturnController::class, 'index']);
    Route::get('sales-returns/{sales_return}', [SalesReturnController::class, 'show']);

    Route::post('delivery-orders/{delivery_order}/sales-returns', [SalesReturnController::class, 'store'])
        ->middleware('permission:sales_return.create,true');
    // Varian body: `delivery_order_id` (ULID/id DO) di payload; cabang diperiksa sebelum validasi.
    Route::post('sales-returns', [SalesReturnController::class, 'storeFromBody'])
        ->middleware('permission:sales_return.create,true');
    Route::put('sales-returns/{sales_return}', [SalesReturnController::class, 'update'])
        ->middleware('permission:sales_return.edit,true');
    Route::delete('sales-returns/{sales_return}', [SalesReturnController::class, 'destroy'])
        ->middleware('permission:sales_return.delete,true');

    Route::post('sales-returns/{sales_return}/confirm', [SalesReturnController::class, 'confirm'])
        ->middleware('permission:sales_return.confirm,true');
    // Otorisasi status-gated di controller/action: draft -> sales_return.edit, confirmed -> sales_return.confirm.
    Route::post('sales-returns/{sales_return}/cancel', [SalesReturnController::class, 'cancel']);
});
