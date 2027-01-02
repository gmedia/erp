<?php

use App\Http\Controllers\BudgetController;
use App\Http\Controllers\BudgetRevisionController;
use App\Http\Controllers\BudgetThresholdAlertController;
use App\Http\Controllers\BudgetVarianceReportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:budget,true'])->group(function () {
    Route::get('budgets', [BudgetController::class, 'index']);
    Route::get('budgets/{budget}', [BudgetController::class, 'show']);
    Route::post('budgets/export', [BudgetController::class, 'export']);

    Route::post('budgets', [BudgetController::class, 'store'])
        ->middleware('permission:budget.create,true');
    Route::put('budgets/{budget}', [BudgetController::class, 'update'])
        ->middleware('permission:budget.edit,true');
    Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])
        ->middleware('permission:budget.delete,true');
    Route::post('budgets/{budget}/approve', [BudgetController::class, 'approve'])
        ->middleware('permission:budget.edit,true');
    Route::post('budgets/{budget}/lock', [BudgetController::class, 'lock'])
        ->middleware('permission:budget.edit,true');

    // Revisi anggaran beraudit (#2357).
    Route::get('budget-revisions', [BudgetRevisionController::class, 'index']);
    Route::get('budgets/{budget}/revisions', [BudgetRevisionController::class, 'forBudget']);
    Route::get('budgets/{budget}/revisions/{revision}', [BudgetRevisionController::class, 'show']);
    Route::post('budgets/{budget}/revisions', [BudgetRevisionController::class, 'store'])
        ->middleware('permission:budget.revise,true');
    Route::post('budgets/{budget}/revisions/{revision}/approve', [BudgetRevisionController::class, 'approve'])
        ->middleware('permission:budget.approve_revision,true');
    Route::post('budgets/{budget}/revisions/{revision}/reject', [BudgetRevisionController::class, 'reject'])
        ->middleware('permission:budget.approve_revision,true');
    Route::delete('budgets/{budget}/revisions/{revision}', [BudgetRevisionController::class, 'destroy'])
        ->middleware('permission:budget.revise,true');

    // Peringatan ambang anggaran 80/90/100% (#2357).
    Route::get('budget-alerts', [BudgetThresholdAlertController::class, 'index'])
        ->middleware('permission:budget.view_alerts,true');
    Route::get('budget-alerts/{alert}', [BudgetThresholdAlertController::class, 'show'])
        ->middleware('permission:budget.view_alerts,true');
    Route::post('budget-alerts/{alert}/acknowledge', [BudgetThresholdAlertController::class, 'acknowledge'])
        ->middleware('permission:budget.acknowledge_alert,true');
});

Route::middleware(['auth:sanctum', 'permission-any:budget,purchase_request,purchase_order'])->group(function () {
    Route::post('budgets/check-commitment', [BudgetController::class, 'checkCommitment']);
});

Route::middleware(['auth:sanctum', 'permission:budget_variance_report,true'])->group(function () {
    Route::get('reports/budget-variance', [BudgetVarianceReportController::class, 'index']);
    Route::post('reports/budget-variance/export', [BudgetVarianceReportController::class, 'export']);
});
