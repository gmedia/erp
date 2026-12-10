<?php

use App\Http\Controllers\Pos\PosStockVarianceController;
use Illuminate\Support\Facades\Route;

// Back-office POS (T6C-POS-PR11, #1265). Wajib berada di dalam grup `auth:sanctum` +
// `RejectRestrictedTokenOnGeneralApi` pada routes/api.php agar token kasir `pos:operate` ditolak 403.
Route::prefix('pos')->group(function () {
    Route::middleware('permission:pos.stock_variance.view,true')->group(function () {
        Route::get('stock-variances', [PosStockVarianceController::class, 'index']);
        Route::get('stock-variances/{posStockVariance}', [PosStockVarianceController::class, 'show']);
    });

    Route::post('stock-variances/{posStockVariance}/reconcile', [PosStockVarianceController::class, 'reconcile'])
        ->middleware('permission:pos.stock_variance.reconcile,true');
});
