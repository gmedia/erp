<?php

use App\Http\Controllers\Pivot\PivotReportController;
use App\Http\Controllers\Pivot\PivotReportDefinitionController;
use App\Services\Pivot\DeliverScheduledPivotReportService;
use Illuminate\Support\Facades\Route;

// Pivot BI ad-hoc (T6A-PR8, #1420). Setiap rute non-GET wajib memakai middleware izin dengan flag strict.
Route::middleware('permission:pivot_report,true')->group(function () {
    Route::get('pivot-datasets', [PivotReportController::class, 'datasets']);

    Route::get('pivot-report-definitions', [PivotReportDefinitionController::class, 'index']);
    Route::get('pivot-report-definitions/{pivot_report_definition}', [PivotReportDefinitionController::class, 'show']);

    Route::middleware('permission:pivot_report.create,true')->group(function () {
        Route::post('pivot-report-definitions', [PivotReportDefinitionController::class, 'store']);
    });

    Route::middleware('permission:pivot_report.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'pivot-report-definitions/{pivot_report_definition}', [PivotReportDefinitionController::class, 'update']);
    });

    Route::middleware('permission:pivot_report.delete,true')->group(function () {
        Route::delete('pivot-report-definitions/{pivot_report_definition}', [PivotReportDefinitionController::class, 'destroy']);
    });

    Route::middleware('permission:pivot_report.run,true')->group(function () {
        Route::post('pivot-reports/run', [PivotReportController::class, 'run']);
        Route::post('pivot-reports/export', [PivotReportController::class, 'export']);
    });

    // Scheduled Pivot BI (T8B-BI1, #1648). Setiap rute non-GET wajib memakai middleware izin strict.
    Route::get('pivot-schedules', [DeliverScheduledPivotReportService::class, 'index']);
    Route::get('pivot-schedules/{pivotReportSchedule}/deliveries', [DeliverScheduledPivotReportService::class, 'deliveries']);
    Route::get('pivot-deliveries/{pivotReportDelivery}/download', [DeliverScheduledPivotReportService::class, 'download']);

    Route::middleware('permission:pivot_report.schedule,true')->group(function () {
        Route::post('pivot-schedules', [DeliverScheduledPivotReportService::class, 'store']);
        Route::match(['put', 'patch'], 'pivot-schedules/{pivotReportSchedule}', [DeliverScheduledPivotReportService::class, 'update']);
        Route::delete('pivot-schedules/{pivotReportSchedule}', [DeliverScheduledPivotReportService::class, 'destroy']);
        Route::post('pivot-schedules/{pivotReportSchedule}/run-now', [DeliverScheduledPivotReportService::class, 'runNow']);
    });
});
