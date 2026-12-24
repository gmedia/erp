<?php

use App\Http\Controllers\DeliveryOrderController;
use Illuminate\Support\Facades\Route;

// Surat jalan O2C (T1B-PR7). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:delivery_order,true')->group(function () {
    // Pilihan SO untuk form surat jalan (baca-saja). Didaftarkan sebelum `{delivery_order}`.
    Route::get('delivery-orders/sales-order-options', [DeliveryOrderController::class, 'salesOrderOptions']);
    Route::get('delivery-orders/sales-order-options/{sales_order}/items', [DeliveryOrderController::class, 'salesOrderItemOptions']);

    Route::get('delivery-orders', [DeliveryOrderController::class, 'index']);
    Route::get('delivery-orders/{delivery_order}', [DeliveryOrderController::class, 'show']);
    Route::get('delivery-orders/{delivery_order}/pdf', [DeliveryOrderController::class, 'pdf']);

    Route::post('delivery-orders', [DeliveryOrderController::class, 'store'])
        ->middleware('permission:delivery_order.create,true');
    Route::put('delivery-orders/{delivery_order}', [DeliveryOrderController::class, 'update'])
        ->middleware('permission:delivery_order.edit,true');
    Route::delete('delivery-orders/{delivery_order}', [DeliveryOrderController::class, 'destroy'])
        ->middleware('permission:delivery_order.delete,true');

    Route::post('delivery-orders/{delivery_order}/dispatch', [DeliveryOrderController::class, 'dispatchOrder'])
        ->middleware('permission:delivery_order.dispatch,true');
    Route::post('delivery-orders/{delivery_order}/deliver', [DeliveryOrderController::class, 'deliver'])
        ->middleware('permission:delivery_order.dispatch,true');
    // Otorisasi status-gated (dispatch untuk dispatched, edit untuk draft) ada di controller/action.
    Route::post('delivery-orders/{delivery_order}/cancel', [DeliveryOrderController::class, 'cancel']);
});
