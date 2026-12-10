<?php

use App\Http\Controllers\Pos\PosBackofficeController;
use App\Http\Controllers\Pos\PosStockVarianceController;
use Illuminate\Support\Facades\Route;

// Back-office POS (T6C-POS-PR11, #1265). Wajib berada di dalam grup `auth:sanctum` +
// `RejectRestrictedTokenOnGeneralApi` pada routes/api.php agar token kasir `pos:operate` ditolak 403.
// Back-Office POS native (T6C-POS-PR12, #1268): master terminal kasir + audit Z-Report shift.
// Semua parameter rute memakai ULID (route key `ulid`).
Route::prefix('pos')->group(function () {
    Route::middleware('permission:pos.stock_variance.view,true')->group(function () {
        Route::get('stock-variances', [PosStockVarianceController::class, 'index']);
        Route::get('stock-variances/{posStockVariance}', [PosStockVarianceController::class, 'show']);
    });

    Route::post('stock-variances/{posStockVariance}/reconcile', [PosStockVarianceController::class, 'reconcile'])
        ->middleware('permission:pos.stock_variance.reconcile,true');

    Route::get('terminals', [PosBackofficeController::class, 'terminals'])
        ->middleware('permission:pos.terminal.view,true');

    Route::post('terminals', [PosBackofficeController::class, 'storeTerminal'])
        ->middleware('permission:pos.terminal.manage,true');

    Route::put('terminals/{posTerminal}', [PosBackofficeController::class, 'updateTerminal'])
        ->middleware('permission:pos.terminal.manage,true');

    Route::post('terminals/{posTerminal}/unbind-device', [PosBackofficeController::class, 'unbindDevice'])
        ->middleware('permission:pos.terminal.manage,true');

    Route::delete('terminals/{posTerminal}', [PosBackofficeController::class, 'destroyTerminal'])
        ->middleware('permission:pos.terminal.manage,true');

    Route::get('shifts', [PosBackofficeController::class, 'shifts'])
        ->middleware('permission:pos.shift.view,true');

    Route::get('shifts/{posShift}', [PosBackofficeController::class, 'showShift'])
        ->middleware('permission:pos.shift.view,true');

    Route::post('shifts/{posShift}/approve-variance', [PosBackofficeController::class, 'approveShiftVariance'])
        ->middleware('permission:pos.shift.approve_variance,true');
});
