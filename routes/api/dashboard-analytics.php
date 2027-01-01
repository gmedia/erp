<?php

use App\Http\Controllers\DashboardLayoutController;
use App\Http\Controllers\PivotAnalyticsController;
use Illuminate\Support\Facades\Route;

// Pivot BI deterministik read-only (#2308). Memakai izin laporan existing `financial_dashboard`.
Route::middleware('permission:financial_dashboard,true')->group(function () {
    Route::get('analytics/pivot', [PivotAnalyticsController::class, 'index']);
    Route::get('analytics/pivot/export', [PivotAnalyticsController::class, 'export']);
});

// Layout widget dasbor milik akun sendiri (#2308): dibatasi auth()->id() + perusahaan aktif.
Route::get('dashboard/layout', [DashboardLayoutController::class, 'show']);
Route::put('dashboard/layout', [DashboardLayoutController::class, 'update']);
Route::delete('dashboard/layout', [DashboardLayoutController::class, 'destroy']);
