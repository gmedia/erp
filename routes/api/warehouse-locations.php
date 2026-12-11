<?php

use App\Http\Controllers\WarehouseLocationController;
use Illuminate\Support\Facades\Route;

// Hierarki lokasi gudang Zone -> Rack -> Bin (T5C1-PR1, #1309).
// Parameter rute memakai ULID (route key `ulid`); id numerik hanya untuk payload FK.
Route::middleware('permission:warehouse_location,true')->group(function () {
    Route::get('warehouse-zones', [WarehouseLocationController::class, 'zoneIndex'])->name('warehouse-zones.index');
    Route::post('warehouse-zones', [WarehouseLocationController::class, 'zoneStore'])
        ->middleware('permission:warehouse_location.create,true')
        ->name('warehouse-zones.store');
    Route::get('warehouse-zones/{warehouseZone}', [WarehouseLocationController::class, 'zoneShow'])->name('warehouse-zones.show');
    Route::put('warehouse-zones/{warehouseZone}', [WarehouseLocationController::class, 'zoneUpdate'])
        ->middleware('permission:warehouse_location.edit,true')
        ->name('warehouse-zones.update');
    Route::delete('warehouse-zones/{warehouseZone}', [WarehouseLocationController::class, 'zoneDestroy'])
        ->middleware('permission:warehouse_location.delete,true')
        ->name('warehouse-zones.destroy');

    Route::get('warehouse-racks', [WarehouseLocationController::class, 'rackIndex'])->name('warehouse-racks.index');
    Route::post('warehouse-racks', [WarehouseLocationController::class, 'rackStore'])
        ->middleware('permission:warehouse_location.create,true')
        ->name('warehouse-racks.store');
    Route::get('warehouse-racks/{warehouseRack}', [WarehouseLocationController::class, 'rackShow'])->name('warehouse-racks.show');
    Route::put('warehouse-racks/{warehouseRack}', [WarehouseLocationController::class, 'rackUpdate'])
        ->middleware('permission:warehouse_location.edit,true')
        ->name('warehouse-racks.update');
    Route::delete('warehouse-racks/{warehouseRack}', [WarehouseLocationController::class, 'rackDestroy'])
        ->middleware('permission:warehouse_location.delete,true')
        ->name('warehouse-racks.destroy');

    Route::get('warehouse-bins', [WarehouseLocationController::class, 'binIndex'])->name('warehouse-bins.index');
    Route::post('warehouse-bins', [WarehouseLocationController::class, 'binStore'])
        ->middleware('permission:warehouse_location.create,true')
        ->name('warehouse-bins.store');
    Route::get('warehouse-bins/{warehouseBin}', [WarehouseLocationController::class, 'binShow'])->name('warehouse-bins.show');
    Route::put('warehouse-bins/{warehouseBin}', [WarehouseLocationController::class, 'binUpdate'])
        ->middleware('permission:warehouse_location.edit,true')
        ->name('warehouse-bins.update');
    Route::delete('warehouse-bins/{warehouseBin}', [WarehouseLocationController::class, 'binDestroy'])
        ->middleware('permission:warehouse_location.delete,true')
        ->name('warehouse-bins.destroy');
});
