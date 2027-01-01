<?php

use App\Http\Controllers\ManagementPerformanceMeasureController;
use Illuminate\Support\Facades\Route;

// Definisi opsional Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) PSAK 118 (#2287).
Route::middleware('permission:management_performance_measure,true')
    ->prefix('management-performance-measures')
    ->group(function () {
        Route::get('/', [ManagementPerformanceMeasureController::class, 'index']);
        Route::get('accounts', [ManagementPerformanceMeasureController::class, 'accounts']);
        Route::get('{managementPerformanceMeasure}', [ManagementPerformanceMeasureController::class, 'show']);
        Route::post('/', [ManagementPerformanceMeasureController::class, 'store'])
            ->middleware('permission:management_performance_measure.create,true');
        Route::put('{managementPerformanceMeasure}', [ManagementPerformanceMeasureController::class, 'update'])
            ->middleware('permission:management_performance_measure.edit,true');
        Route::delete('{managementPerformanceMeasure}', [ManagementPerformanceMeasureController::class, 'destroy'])
            ->middleware('permission:management_performance_measure.delete,true');
    });
