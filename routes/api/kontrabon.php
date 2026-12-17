<?php

use App\Http\Controllers\KontrabonController;
use Illuminate\Support\Facades\Route;

// Kontrabon / Tukar Faktur (T7B1-PR3, #1582). URL publik memakai ULID (`{kontrabon}`).
Route::middleware(['auth:sanctum', 'permission:kontrabon,true'])->group(function () {
    Route::get('kontrabons', [KontrabonController::class, 'index']);
    Route::get('kontrabons/{kontrabon}', [KontrabonController::class, 'show']);

    Route::post('kontrabons', [KontrabonController::class, 'store'])
        ->middleware('permission:kontrabon.create,true');
    Route::put('kontrabons/{kontrabon}', [KontrabonController::class, 'update'])
        ->middleware('permission:kontrabon.edit,true');
    Route::patch('kontrabons/{kontrabon}', [KontrabonController::class, 'update'])
        ->middleware('permission:kontrabon.edit,true');
    Route::delete('kontrabons/{kontrabon}', [KontrabonController::class, 'destroy'])
        ->middleware('permission:kontrabon.delete,true');

    Route::post('kontrabons/{kontrabon}/acknowledge', [KontrabonController::class, 'acknowledge'])
        ->middleware('permission:kontrabon.acknowledge,true');
    Route::post('kontrabons/{kontrabon}/complete', [KontrabonController::class, 'complete'])
        ->middleware('permission:kontrabon.edit,true');
    Route::post('kontrabons/{kontrabon}/cancel', [KontrabonController::class, 'cancel'])
        ->middleware('permission:kontrabon.edit,true');
});
