<?php

use App\Http\Controllers\Emeterai\EmeteraiController;
use Illuminate\Support\Facades\Route;

// e-Meterai (UU Bea Meterai No. 10/2020, T7B2-PR4, #1623). URL publik DocumentStamp memakai ULID.
Route::middleware(['auth:sanctum', 'permission:emeterai,true'])->group(function () {
    Route::get('emeterai/config', [EmeteraiController::class, 'showConfig']);
    Route::get('emeterai/eligible-documents', [EmeteraiController::class, 'eligibleDocuments']);
    Route::get('emeterai/stamps', [EmeteraiController::class, 'index']);
    Route::get('emeterai/stamps/{documentStamp}', [EmeteraiController::class, 'show']);
    Route::get('emeterai/stamps/{documentStamp}/pdf', [EmeteraiController::class, 'downloadPdf']);

    Route::put('emeterai/config', [EmeteraiController::class, 'updateConfig'])
        ->middleware('permission:emeterai.manage,true');
    Route::post('emeterai/stamps', [EmeteraiController::class, 'storeAndStamp'])
        ->middleware('permission:emeterai.stamp,true');
    Route::post('emeterai/stamps/{documentStamp}/void', [EmeteraiController::class, 'void'])
        ->middleware('permission:emeterai.void,true');
});
