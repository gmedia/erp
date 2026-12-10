<?php

use App\Http\Controllers\WarehousePickWaveController;
use Illuminate\Support\Facades\Route;

// Wave picking (T5C1-PR4, #1317). Parameter rute memakai ULID; id numerik hanya untuk payload FK.
Route::middleware('permission:warehouse_pick_wave,true')->group(function (): void {
    Route::get('warehouse-pick-waves', [WarehousePickWaveController::class, 'index'])
        ->name('warehouse-pick-waves.index');
    Route::post('warehouse-pick-waves', [WarehousePickWaveController::class, 'store'])
        ->middleware('permission:warehouse_pick_wave.create,true')
        ->name('warehouse-pick-waves.store');
    Route::get('warehouse-pick-waves/eligible-delivery-orders', [WarehousePickWaveController::class, 'eligibleDeliveryOrders'])
        ->name('warehouse-pick-waves.eligible-delivery-orders');
    Route::get('warehouse-pick-waves/{warehousePickWave}/pick-list', [WarehousePickWaveController::class, 'pickList'])
        ->name('warehouse-pick-waves.pick-list');
    Route::get('warehouse-pick-waves/{warehousePickWave}', [WarehousePickWaveController::class, 'show'])
        ->name('warehouse-pick-waves.show');
    Route::post('warehouse-pick-waves/{warehousePickWave}/release', [WarehousePickWaveController::class, 'release'])
        ->middleware('permission:warehouse_pick_wave.release,true')
        ->name('warehouse-pick-waves.release');
    Route::post(
        'warehouse-pick-waves/{warehousePickWave}/tasks/{warehousePickTask}/confirm-pick',
        [WarehousePickWaveController::class, 'confirmPick'],
    )
        ->middleware('permission:warehouse_pick_wave.confirm_pick,true')
        ->name('warehouse-pick-waves.confirm-pick');
    Route::post(
        'warehouse-pick-waves/{warehousePickWave}/confirm-sortation',
        [WarehousePickWaveController::class, 'confirmSortation'],
    )
        ->middleware('permission:warehouse_pick_wave.confirm_sortation,true')
        ->name('warehouse-pick-waves.confirm-sortation');
    Route::post('warehouse-pick-waves/{warehousePickWave}/cancel', [WarehousePickWaveController::class, 'cancel'])
        ->middleware('permission:warehouse_pick_wave.cancel,true')
        ->name('warehouse-pick-waves.cancel');
});
