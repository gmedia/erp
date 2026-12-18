<?php

use App\Http\Controllers\Manufacturing\ManufacturingOutputController;
use Illuminate\Support\Facades\Route;

// Output process manufacturing co-product & by-product (T9B-PR3, #1683).
// Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:bom.edit,true')->group(function () {
    Route::get('manufacturing-outputs/bom-versions/{bomVersion}', [ManufacturingOutputController::class, 'showBomOutputs']);
    Route::put('manufacturing-outputs/bom-versions/{bomVersion}', [ManufacturingOutputController::class, 'syncBomOutputs']);
});

Route::middleware('permission:production_order.edit,true')->group(function () {
    Route::get('manufacturing-outputs/production-orders/{productionOrder}', [ManufacturingOutputController::class, 'showOrderOutputs']);
    Route::put('manufacturing-outputs/production-orders/{productionOrder}', [ManufacturingOutputController::class, 'syncOrderOutputs']);
    Route::post('manufacturing-outputs/production-orders/{productionOrder}/preview-allocation', [ManufacturingOutputController::class, 'previewAllocation']);
});
