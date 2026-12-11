<?php

use App\Http\Controllers\Manufacturing\ProductionCostVarianceController;
use Illuminate\Support\Facades\Route;

// Laporan Standard-vs-Actual Production Cost Variance (Track 6B, T6B-PR7, #1345).
Route::get('manufacturing/production-cost-variance', [ProductionCostVarianceController::class, 'index'])
    ->middleware('permission:production_cost_variance_report,true');
