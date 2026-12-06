<?php

use App\Http\Controllers\LandedCostController;
use Illuminate\Support\Facades\Route;

// Landed cost (T2B-PR7, #1015). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:landed_cost,true')->group(function () {
    Route::get('landed-costs', [LandedCostController::class, 'index']);

    Route::post('landed-costs', [LandedCostController::class, 'store'])
        ->middleware('permission:landed_cost.create,true');

    Route::get('landed-costs/{landedCost}', [LandedCostController::class, 'show']);

    Route::put('landed-costs/{landedCost}', [LandedCostController::class, 'update'])
        ->middleware('permission:landed_cost.edit,true');

    Route::delete('landed-costs/{landedCost}', [LandedCostController::class, 'destroy'])
        ->middleware('permission:landed_cost.delete,true');

    Route::post('landed-costs/{landedCost}/post', [LandedCostController::class, 'post'])
        ->middleware('permission:landed_cost.post,true');

    Route::post('landed-costs/{landedCost}/cancel', [LandedCostController::class, 'cancel'])
        ->middleware('permission:landed_cost.post,true');
});
