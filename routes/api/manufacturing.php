<?php

use App\Http\Controllers\Manufacturing\BillOfMaterialController;
use App\Http\Controllers\Manufacturing\ProductionOrderController;
use Illuminate\Support\Facades\Route;

// BOM multi-level berversi (T4B-PR2, #1080). Parameter rute memakai ULID (route key `ulid`);
// `{version}` adalah ULID versi milik header tersebut.
Route::middleware('permission:bom,true')->group(function () {
    Route::get('boms', [BillOfMaterialController::class, 'index']);
    Route::get('boms/{bom}', [BillOfMaterialController::class, 'show']);
    Route::get('boms/{bom}/explode', [BillOfMaterialController::class, 'explode']);

    Route::post('boms', [BillOfMaterialController::class, 'store'])
        ->middleware('permission:bom.create,true');
    Route::put('boms/{bom}', [BillOfMaterialController::class, 'update'])
        ->middleware('permission:bom.edit,true');
    Route::delete('boms/{bom}', [BillOfMaterialController::class, 'destroy'])
        ->middleware('permission:bom.delete,true');
    Route::post('boms/{bom}/versions/{version}/activate', [BillOfMaterialController::class, 'activate'])
        ->middleware('permission:bom.edit,true');
    Route::post('boms/{bom}/versions/{version}/archive', [BillOfMaterialController::class, 'archiveVersion'])
        ->middleware('permission:bom.edit,true');
    Route::post('boms/{bom}/versions/{version}/clone', [BillOfMaterialController::class, 'cloneVersion'])
        ->middleware('permission:bom.create,true');
});

// Perintah produksi (T4B-PR3a, #1084). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:production_order,true')->group(function () {
    Route::get('production-orders', [ProductionOrderController::class, 'index']);
    Route::get('production-orders/{productionOrder}', [ProductionOrderController::class, 'show']);

    Route::post('production-orders', [ProductionOrderController::class, 'store'])
        ->middleware('permission:production_order.create,true');
    Route::put('production-orders/{productionOrder}', [ProductionOrderController::class, 'update'])
        ->middleware('permission:production_order.edit,true');
    Route::delete('production-orders/{productionOrder}', [ProductionOrderController::class, 'destroy'])
        ->middleware('permission:production_order.delete,true');
    Route::post('production-orders/{productionOrder}/submit', [ProductionOrderController::class, 'submit'])
        ->middleware('permission:production_order.edit,true');
    Route::post('production-orders/{productionOrder}/release', [ProductionOrderController::class, 'release'])
        ->middleware('permission:production_order.release,true');
    Route::post('production-orders/{productionOrder}/cancel', [ProductionOrderController::class, 'cancel'])
        ->middleware('permission:production_order.edit,true');

    // Posting stok + jurnal WIP (T4B-PR3b, #1094).
    Route::post('production-orders/{productionOrder}/issue', [ProductionOrderController::class, 'issue'])
        ->middleware('permission:production_order.consume,true');
    Route::post('production-orders/{productionOrder}/complete', [ProductionOrderController::class, 'complete'])
        ->middleware('permission:production_order.complete,true');
    Route::post('production-orders/{productionOrder}/reverse', [ProductionOrderController::class, 'reverse'])
        ->middleware('permission:production_order.reverse,true');
});
