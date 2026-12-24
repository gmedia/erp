<?php

use App\Http\Controllers\SalesOrderController;
use Illuminate\Support\Facades\Route;

// Pesanan penjualan O2C (T1B-PR6). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:sales_order,true')->group(function () {
    Route::get('sales-orders', [SalesOrderController::class, 'index']);
    Route::get('sales-orders/{sales_order}', [SalesOrderController::class, 'show']);
    Route::get('sales-orders/{sales_order}/pdf', [SalesOrderController::class, 'pdf']);

    Route::post('sales-orders', [SalesOrderController::class, 'store'])
        ->middleware('permission:sales_order.create,true');
    Route::put('sales-orders/{sales_order}', [SalesOrderController::class, 'update'])
        ->middleware('permission:sales_order.edit,true');
    Route::delete('sales-orders/{sales_order}', [SalesOrderController::class, 'destroy'])
        ->middleware('permission:sales_order.delete,true');

    Route::post('sales-orders/{sales_order}/confirm', [SalesOrderController::class, 'confirm'])
        ->middleware('permission:sales_order.approve,true');
    Route::post('sales-orders/{sales_order}/cancel', [SalesOrderController::class, 'cancel'])
        ->middleware('permission:sales_order.edit,true');
    Route::post('sales-orders/{sales_order}/create-invoice', [SalesOrderController::class, 'createInvoice'])
        ->middleware('permission:sales_order.edit,true');
    Route::post('sales-orders/{sales_order}/milestones/{milestone}/bill', [SalesOrderController::class, 'billMilestone'])
        ->middleware('permission:sales_order.edit,true');
});
