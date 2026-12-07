<?php

use App\Http\Controllers\Hr\EmployeeLeaveBalanceController;
use App\Http\Controllers\Hr\EssLeaveController;
use App\Http\Controllers\Hr\LeaveRequestController;
use App\Http\Controllers\Hr\LeaveTypeController;
use Illuminate\Support\Facades\Route;

// Manajemen cuti (T3A-PR3a, #1046). Route ESS didaftarkan lebih dulu agar segmen `ess` tidak
// tertangkap binding route HR. Izin granular: baca = hr_leave, tulis = hr_leave.create|edit|delete,
// keputusan = hr_leave.approve.

Route::middleware('permission:ess,true')->prefix('ess')->group(function () {
    Route::get('leave-balances', [EssLeaveController::class, 'balances']);
    Route::get('leave-requests', [EssLeaveController::class, 'index']);
    Route::post('leave-requests', [EssLeaveController::class, 'store']);
    Route::post('leave-requests/{leave_request}/submit', [EssLeaveController::class, 'submit']);
    Route::post('leave-requests/{leave_request}/cancel', [EssLeaveController::class, 'cancel']);
});

Route::middleware('permission:hr_leave,true')->group(function () {
    Route::get('leave-types', [LeaveTypeController::class, 'index']);
    Route::get('leave-types/{leave_type}', [LeaveTypeController::class, 'show']);
    Route::post('leave-types', [LeaveTypeController::class, 'store'])->middleware('permission:hr_leave.create,true');
    Route::put('leave-types/{leave_type}', [LeaveTypeController::class, 'update'])->middleware('permission:hr_leave.edit,true');
    Route::delete('leave-types/{leave_type}', [LeaveTypeController::class, 'destroy'])->middleware('permission:hr_leave.delete,true');

    Route::get('employee-leave-balances', [EmployeeLeaveBalanceController::class, 'index']);
    Route::get('employee-leave-balances/{employee_leave_balance}', [EmployeeLeaveBalanceController::class, 'show']);
    Route::post('employee-leave-balances', [EmployeeLeaveBalanceController::class, 'store'])->middleware('permission:hr_leave.create,true');
    Route::put('employee-leave-balances/{employee_leave_balance}', [EmployeeLeaveBalanceController::class, 'update'])->middleware('permission:hr_leave.edit,true');
    Route::delete('employee-leave-balances/{employee_leave_balance}', [EmployeeLeaveBalanceController::class, 'destroy'])->middleware('permission:hr_leave.delete,true');

    Route::get('leave-requests', [LeaveRequestController::class, 'index']);
    Route::get('leave-requests/{leave_request}', [LeaveRequestController::class, 'show']);
    Route::post('leave-requests', [LeaveRequestController::class, 'store'])->middleware('permission:hr_leave.create,true');
    Route::put('leave-requests/{leave_request}', [LeaveRequestController::class, 'update'])->middleware('permission:hr_leave.edit,true');
    Route::delete('leave-requests/{leave_request}', [LeaveRequestController::class, 'destroy'])->middleware('permission:hr_leave.delete,true');
    Route::post('leave-requests/{leave_request}/submit', [LeaveRequestController::class, 'submit'])->middleware('permission:hr_leave.create,true');
    Route::post('leave-requests/{leave_request}/approve', [LeaveRequestController::class, 'approve'])->middleware('permission:hr_leave.approve,true');
    Route::post('leave-requests/{leave_request}/reject', [LeaveRequestController::class, 'reject'])->middleware('permission:hr_leave.approve,true');
    Route::post('leave-requests/{leave_request}/cancel', [LeaveRequestController::class, 'cancel'])->middleware('permission:hr_leave.edit,true');
});
