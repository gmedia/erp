<?php

use App\Http\Controllers\Accounting\GlScaleCursorController;
use Illuminate\Support\Facades\Route;

Route::prefix('gl-scale')->group(function () {
    Route::middleware('permission-any:general_ledger_report,journal_entry')->group(function () {
        Route::get('journal-lines', [GlScaleCursorController::class, 'journalLines']);
    });

    Route::middleware('permission:stock_movement,true')->group(function () {
        Route::get('stock-movements', [GlScaleCursorController::class, 'stockMovements']);
    });
});
