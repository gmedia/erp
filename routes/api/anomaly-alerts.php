<?php

use App\Http\Controllers\AnomalyGuard\FinancialAnomalyAlertController;
use Illuminate\Support\Facades\Route;

// Proactive Financial Anomaly Guard (T8A-PR4, #1655). URL publik memakai ULID.
Route::middleware(['auth:sanctum', 'permission:anomaly_alert,true'])->group(function () {
    Route::get('anomaly-alerts', [FinancialAnomalyAlertController::class, 'index']);
    Route::get('anomaly-alerts/{financialAnomalyAlert}', [FinancialAnomalyAlertController::class, 'show']);
    Route::post('anomaly-alerts/scan', [FinancialAnomalyAlertController::class, 'scan'])
        ->middleware('permission:anomaly_alert.scan,true');
    Route::post('anomaly-alerts/{financialAnomalyAlert}/resolve', [FinancialAnomalyAlertController::class, 'resolve'])
        ->middleware('permission:anomaly_alert.resolve,true');
});
