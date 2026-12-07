<?php

use App\Http\Controllers\Hr\EssOvertimeRequestController;
use App\Http\Controllers\Hr\OvertimeRateConfigController;
use App\Http\Controllers\Hr\OvertimeRequestController;
use Illuminate\Support\Facades\Route;

// Tarif lembur PP 35/2021 (T3A-PR3b #1044).
Route::middleware('permission:hr_overtime,true')->group(function () {
    Route::get('overtime-rate-configs', [OvertimeRateConfigController::class, 'index']);
    Route::get('overtime-rate-configs/{overtime_rate_config}', [OvertimeRateConfigController::class, 'show']);

    Route::middleware('permission:hr_overtime.create,true')->group(function () {
        Route::post('overtime-rate-configs', [OvertimeRateConfigController::class, 'store']);
    });

    Route::middleware('permission:hr_overtime.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'overtime-rate-configs/{overtime_rate_config}', [OvertimeRateConfigController::class, 'update']);
    });

    Route::middleware('permission:hr_overtime.delete,true')->group(function () {
        Route::delete('overtime-rate-configs/{overtime_rate_config}', [OvertimeRateConfigController::class, 'destroy']);
    });
});

// Pengajuan lembur untuk HR/admin.
Route::middleware('permission:hr_overtime,true')->group(function () {
    Route::get('overtime-requests', [OvertimeRequestController::class, 'index']);
    Route::get('overtime-requests/{overtime_request}', [OvertimeRequestController::class, 'show']);

    Route::middleware('permission:hr_overtime.create,true')->group(function () {
        Route::post('overtime-requests', [OvertimeRequestController::class, 'store']);
        Route::post('overtime-requests/{overtime_request}/submit', [OvertimeRequestController::class, 'submit']);
    });

    Route::middleware('permission:hr_overtime.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'overtime-requests/{overtime_request}', [OvertimeRequestController::class, 'update']);
        Route::post('overtime-requests/{overtime_request}/cancel', [OvertimeRequestController::class, 'cancel']);
    });

    Route::middleware('permission:hr_overtime.delete,true')->group(function () {
        Route::delete('overtime-requests/{overtime_request}', [OvertimeRequestController::class, 'destroy']);
    });

    Route::middleware('permission:hr_overtime.approve,true')->group(function () {
        Route::post('overtime-requests/{overtime_request}/approve', [OvertimeRequestController::class, 'approve']);
        Route::post('overtime-requests/{overtime_request}/reject', [OvertimeRequestController::class, 'reject']);
    });
});

// Self-service karyawan (ESS). Identitas diambil dari sesi, bukan dari body.
Route::middleware('permission:ess,true')->prefix('ess')->group(function () {
    Route::get('overtime-requests', [EssOvertimeRequestController::class, 'index']);
    Route::post('overtime-requests', [EssOvertimeRequestController::class, 'store']);
    Route::post('overtime-requests/{overtime_request}/submit', [EssOvertimeRequestController::class, 'submit']);
    Route::post('overtime-requests/{overtime_request}/cancel', [EssOvertimeRequestController::class, 'cancel']);
});
