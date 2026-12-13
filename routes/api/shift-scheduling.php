<?php

use App\Http\Controllers\ShiftScheduling\OvertimeRuleController;
use App\Http\Controllers\ShiftScheduling\ShiftPatternController;
use App\Http\Controllers\ShiftScheduling\ShiftRotationController;
use App\Http\Controllers\ShiftScheduling\ShiftSwapRequestController;
use Illuminate\Support\Facades\Route;

// Penjadwalan shift kompleks (T6D-PR5, #1395). Setiap rute non-GET wajib memakai middleware izin dengan flag strict.
Route::middleware('permission:shift_schedule,true')->group(function () {
    Route::get('shift-patterns', [ShiftPatternController::class, 'index']);
    Route::get('shift-patterns/{shift_pattern}', [ShiftPatternController::class, 'show']);

    Route::middleware('permission:shift_schedule.pattern.create,true')->group(function () {
        Route::post('shift-patterns', [ShiftPatternController::class, 'store']);
    });

    Route::middleware('permission:shift_schedule.pattern.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'shift-patterns/{shift_pattern}', [ShiftPatternController::class, 'update']);
    });

    Route::middleware('permission:shift_schedule.pattern.delete,true')->group(function () {
        Route::delete('shift-patterns/{shift_pattern}', [ShiftPatternController::class, 'destroy']);
    });

    // Statis didaftarkan sebelum {shift_rotation} agar tidak tertangkap binding.
    Route::middleware('permission:shift_schedule.rotation.create,true')->group(function () {
        Route::post('shift-rotations/generate', [ShiftRotationController::class, 'generate']);
    });

    Route::get('shift-rotations', [ShiftRotationController::class, 'index']);
    Route::get('shift-rotations/{shift_rotation}', [ShiftRotationController::class, 'show']);

    Route::middleware('permission:shift_schedule.rotation.delete,true')->group(function () {
        Route::delete('shift-rotations/{shift_rotation}', [ShiftRotationController::class, 'destroy']);
    });

    Route::get('shift-swap-requests', [ShiftSwapRequestController::class, 'index']);
    Route::get('shift-swap-requests/{shift_swap_request}', [ShiftSwapRequestController::class, 'show']);

    Route::middleware('permission:shift_schedule.swap.create,true')->group(function () {
        Route::post('shift-swap-requests', [ShiftSwapRequestController::class, 'store']);
    });

    Route::middleware('permission:shift_schedule.swap.edit,true')->group(function () {
        Route::post('shift-swap-requests/{shift_swap_request}/approve', [ShiftSwapRequestController::class, 'approve']);
        Route::post('shift-swap-requests/{shift_swap_request}/reject', [ShiftSwapRequestController::class, 'reject']);
    });

    Route::middleware('permission:shift_schedule.swap.delete,true')->group(function () {
        Route::delete('shift-swap-requests/{shift_swap_request}', [ShiftSwapRequestController::class, 'destroy']);
    });

    Route::get('overtime-rules', [OvertimeRuleController::class, 'index']);
    Route::get('overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'show']);

    Route::middleware('permission:shift_schedule.pattern.create,true')->group(function () {
        Route::post('overtime-rules', [OvertimeRuleController::class, 'store']);
    });

    Route::middleware('permission:shift_schedule.pattern.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'update']);
    });

    Route::middleware('permission:shift_schedule.pattern.delete,true')->group(function () {
        Route::delete('overtime-rules/{overtime_rule}', [OvertimeRuleController::class, 'destroy']);
    });
});
