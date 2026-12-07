<?php

use App\Http\Controllers\CashFlowForecastAdjustmentController;
use App\Http\Controllers\CashFlowForecastController;
use Illuminate\Support\Facades\Route;

// Proyeksi arus kas & penyesuaian manual (T3B-PR3, #1047). Route key adjustment = `ulid` (Rule 10).
Route::middleware('permission:cash_flow_forecast_report,true')->group(function () {
    Route::get('reports/cash-flow-forecast', [CashFlowForecastController::class, 'index']);
    Route::post('reports/cash-flow-forecast/export', [CashFlowForecastController::class, 'export']);

    Route::get('cash-flow-forecast-adjustments', [CashFlowForecastAdjustmentController::class, 'index']);
    Route::post('cash-flow-forecast-adjustments', [CashFlowForecastAdjustmentController::class, 'store']);
    Route::get('cash-flow-forecast-adjustments/{cash_flow_forecast_adjustment}', [CashFlowForecastAdjustmentController::class, 'show']);
    Route::put('cash-flow-forecast-adjustments/{cash_flow_forecast_adjustment}', [CashFlowForecastAdjustmentController::class, 'update']);
    Route::delete('cash-flow-forecast-adjustments/{cash_flow_forecast_adjustment}', [CashFlowForecastAdjustmentController::class, 'destroy']);
});
