<?php

use App\Http\Controllers\WarehouseController;
use Illuminate\Support\Facades\Route;

// Opsi dropdown WMS (halaman lokasi & wave picking) boleh dibaca dengan salah satu izin;
// aksi tulis tetap memerlukan izin `warehouse.*` di grup bawah.
Route::get('warehouses', [WarehouseController::class, 'index'])
    ->middleware('permission-any:warehouse,warehouse_location,warehouse_pick_wave');

Route::middleware('permission:warehouse,true')->group(function () {
    Route::get('warehouses/{warehouse}', [WarehouseController::class, 'show']);

    Route::post('warehouses', [WarehouseController::class, 'store'])
        ->middleware('permission:warehouse.create,true');

    Route::put('warehouses/{warehouse}', [WarehouseController::class, 'update'])
        ->middleware('permission:warehouse.edit,true');

    Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])
        ->middleware('permission:warehouse.delete,true');
    Route::post('warehouses/export', [WarehouseController::class, 'export']);
    Route::post('warehouses/import', [WarehouseController::class, 'import'])
        ->middleware('permission:warehouse.create,true');
});
