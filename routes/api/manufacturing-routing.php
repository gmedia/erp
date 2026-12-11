<?php

use App\Http\Controllers\Manufacturing\BomRoutingController;
use App\Http\Controllers\Manufacturing\WorkCenterController;
use Illuminate\Support\Facades\Route;

// Master Work Center (Track 6B, T6B-PR1, #1332). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:work_center,true')->group(function () {
    Route::get('work-centers', [WorkCenterController::class, 'index']);
    Route::get('work-centers/{workCenter}', [WorkCenterController::class, 'show']);

    Route::post('work-centers', [WorkCenterController::class, 'store'])
        ->middleware('permission:work_center.create,true');
    Route::put('work-centers/{workCenter}', [WorkCenterController::class, 'update'])
        ->middleware('permission:work_center.edit,true');
    Route::delete('work-centers/{workCenter}', [WorkCenterController::class, 'destroy'])
        ->middleware('permission:work_center.delete,true');
});

// Routing BOM + operasi berurutan (Track 6B, T6B-PR1, #1332). Parameter rute memakai ULID.
Route::middleware('permission:bom_routing,true')->group(function () {
    Route::get('bom-routings', [BomRoutingController::class, 'index']);
    Route::get('bom-routings/{bomRouting}', [BomRoutingController::class, 'show']);

    Route::post('bom-routings', [BomRoutingController::class, 'store'])
        ->middleware('permission:bom_routing.create,true');
    Route::put('bom-routings/{bomRouting}', [BomRoutingController::class, 'update'])
        ->middleware('permission:bom_routing.edit,true');
    Route::delete('bom-routings/{bomRouting}', [BomRoutingController::class, 'destroy'])
        ->middleware('permission:bom_routing.delete,true');
});
