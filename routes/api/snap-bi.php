<?php

use App\Http\Controllers\Banking\SnapBiConnectionController;
use Illuminate\Support\Facades\Route;

// Konektor Bank Indonesia SNAP BI (T7B2-PR2, #1621). URL publik memakai ULID (`{connection}`).
Route::middleware(['auth:sanctum', 'permission:snap_bi,true'])->group(function () {
    Route::get('snap-bi/connections', [SnapBiConnectionController::class, 'index']);
    Route::get('snap-bi/connections/{connection}', [SnapBiConnectionController::class, 'show']);
    Route::get('snap-bi/connections/{connection}/webhook-events', [SnapBiConnectionController::class, 'webhookEvents']);

    Route::middleware('permission:snap_bi.manage,true')->group(function () {
        Route::post('snap-bi/connections', [SnapBiConnectionController::class, 'store']);
        Route::put('snap-bi/connections/{connection}', [SnapBiConnectionController::class, 'update']);
        Route::delete('snap-bi/connections/{connection}', [SnapBiConnectionController::class, 'destroy']);
    });

    Route::middleware('permission:snap_bi.sync,true')->group(function () {
        Route::post(
            'snap-bi/connections/{connection}/balance-inquiry',
            [SnapBiConnectionController::class, 'balanceInquiry'],
        );
        Route::post(
            'snap-bi/connections/{connection}/pull-statement',
            [SnapBiConnectionController::class, 'pullStatement'],
        );
    });
});
