<?php

use App\Http\Controllers\WarehouseReorderPointController;
use Illuminate\Support\Facades\Route;

// Titik pemesanan ulang gudang & peringatan ATP rendah (T2B-PR5, #1000).
// Parameter rute memakai ULID (route key `ulid`). Rute statis didaftarkan sebelum `{warehouseReorderPoint}`.
Route::middleware('permission:warehouse_reorder_point,true')->group(function () {
    Route::get('warehouse-reorder-points', [WarehouseReorderPointController::class, 'index']);
    Route::get('warehouse-reorder-points/low-stock', [WarehouseReorderPointController::class, 'lowStock']);

    Route::post('warehouse-reorder-points/generate-purchase-request', [WarehouseReorderPointController::class, 'generatePurchaseRequest'])
        ->middleware('permission:purchase_request.create,true');

    Route::post('warehouse-reorder-points', [WarehouseReorderPointController::class, 'store'])
        ->middleware('permission:warehouse_reorder_point.create,true');

    Route::get('warehouse-reorder-points/{warehouseReorderPoint}', [WarehouseReorderPointController::class, 'show']);

    Route::put('warehouse-reorder-points/{warehouseReorderPoint}', [WarehouseReorderPointController::class, 'update'])
        ->middleware('permission:warehouse_reorder_point.edit,true');

    Route::delete('warehouse-reorder-points/{warehouseReorderPoint}', [WarehouseReorderPointController::class, 'destroy'])
        ->middleware('permission:warehouse_reorder_point.delete,true');
});
