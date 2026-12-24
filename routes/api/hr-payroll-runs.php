<?php

use App\Http\Controllers\Hr\EssPayslipController;
use App\Http\Controllers\Hr\PayrollRunController;
use Illuminate\Support\Facades\Route;

// Payroll run, slip gaji, dan CSV transfer bank (T3A-PR5a #1055); posting GL, pembayaran, pembalikan (T3A-PR5b #1061).
Route::middleware('permission:hr_payroll,true')->group(function () {
    Route::get('payroll-runs', [PayrollRunController::class, 'index']);
    Route::get('payroll-runs/{payroll_run}', [PayrollRunController::class, 'show']);
    Route::get('payroll-runs/{payroll_run}/items', [PayrollRunController::class, 'items']);
    Route::get('payroll-runs/{payroll_run}/items/{payroll_item}/payslip', [PayrollRunController::class, 'payslip']);
    Route::get('payroll-runs/{payroll_run}/items/{payroll_item}/payslip/pdf', [PayrollRunController::class, 'payslipPdf']);

    Route::middleware('permission:hr_payroll.create,true')->group(function () {
        Route::post('payroll-runs', [PayrollRunController::class, 'store']);
    });

    Route::middleware('permission:hr_payroll.edit,true')->group(function () {
        Route::match(['put', 'patch'], 'payroll-runs/{payroll_run}', [PayrollRunController::class, 'update']);
        Route::post('payroll-runs/{payroll_run}/cancel', [PayrollRunController::class, 'cancel']);
    });

    Route::middleware('permission:hr_payroll.calculate,true')->group(function () {
        Route::post('payroll-runs/{payroll_run}/calculate', [PayrollRunController::class, 'calculate']);
    });

    Route::middleware('permission:hr_payroll.submit,true')->group(function () {
        Route::post('payroll-runs/{payroll_run}/submit', [PayrollRunController::class, 'submit']);
    });

    Route::middleware('permission:hr_payroll.post,true')->group(function () {
        Route::post('payroll-runs/{payroll_run}/post', [PayrollRunController::class, 'post']);
    });

    Route::middleware('permission:hr_payroll.pay,true')->group(function () {
        Route::post('payroll-runs/{payroll_run}/pay', [PayrollRunController::class, 'pay']);
    });

    Route::middleware('permission:hr_payroll.reverse,true')->group(function () {
        Route::post('payroll-runs/{payroll_run}/reverse', [PayrollRunController::class, 'reverse']);
    });

    Route::middleware('permission:hr_payroll.delete,true')->group(function () {
        Route::delete('payroll-runs/{payroll_run}', [PayrollRunController::class, 'destroy']);
    });

    Route::middleware('permission:hr_payroll.export_bank,true')->group(function () {
        Route::get('payroll-runs/{payroll_run}/bank-transfer-csv', [PayrollRunController::class, 'bankTransferCsv']);
    });
});

// Slip gaji self-service karyawan (ESS). Identitas diambil dari sesi, bukan dari klien.
Route::middleware('permission:ess,true')->prefix('ess')->group(function () {
    Route::get('payslips', [EssPayslipController::class, 'index']);
    Route::get('payslips/{payroll_item}', [EssPayslipController::class, 'show']);
    Route::get('payslips/{payroll_item}/pdf', [EssPayslipController::class, 'pdf']);
});
