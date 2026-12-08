<?php

use App\Http\Controllers\Consolidation\ConsolidationController;
use Illuminate\Support\Facades\Route;

// Konsolidasi grup (T4D-PR5, #1098). Hanya admin lintas perusahaan (`view_all_companies`) yang boleh
// mengakses; parameter rute memakai ULID.
Route::middleware(['permission:view_all_companies,true', 'permission:consolidation_report,true'])->group(function () {
    Route::get('consolidation-runs', [ConsolidationController::class, 'index']);
    Route::get('consolidation-runs/{consolidationRun}', [ConsolidationController::class, 'show']);
    Route::get('consolidation-runs/{consolidationRun}/export', [ConsolidationController::class, 'export']);

    Route::middleware('permission:consolidation_report.run,true')->group(function () {
        Route::post('consolidation-runs', [ConsolidationController::class, 'store']);
        Route::post('consolidation-runs/{consolidationRun}/recompute', [ConsolidationController::class, 'recompute']);
        Route::post('consolidation-runs/{consolidationRun}/eliminations', [ConsolidationController::class, 'storeElimination']);
        Route::delete('consolidation-runs/{consolidationRun}/eliminations/{elimination}', [ConsolidationController::class, 'destroyElimination']);
        Route::post('consolidation-runs/{consolidationRun}/lock', [ConsolidationController::class, 'lock']);
    });
});
