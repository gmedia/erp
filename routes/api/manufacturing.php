<?php

use App\Http\Controllers\Manufacturing\BillOfMaterialController;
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
