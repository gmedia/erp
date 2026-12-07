<?php

use App\Http\Controllers\Hr\BpjsRateConfigController;
use App\Http\Controllers\Hr\EmployeeSalaryComponentController;
use App\Http\Controllers\Hr\PayrollComponentController;
use App\Http\Controllers\Hr\PayrollTaxPreviewController;
use App\Http\Controllers\Hr\Pph21ProgressiveBracketController;
use App\Http\Controllers\Hr\Pph21PtkpConfigController;
use App\Http\Controllers\Hr\Pph21TerBracketController;
use Illuminate\Support\Facades\Route;

// Aturan payroll: komponen gaji, tarif PPh 21 (TER, Pasal 17, PTKP), dan BPJS (T3A-PR4, #1037).
// Parameter rute memakai ULID (route key `ulid`). Baca: hr_payroll; tulis: hr_payroll.edit.
Route::middleware('permission:hr_payroll,true')->group(function () {
    Route::get('payroll-components', [PayrollComponentController::class, 'index']);
    Route::get('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'show']);

    Route::get('employee-salary-components', [EmployeeSalaryComponentController::class, 'index']);
    Route::get('employee-salary-components/{employeeSalaryComponent}', [EmployeeSalaryComponentController::class, 'show']);

    Route::get('pph21-ter-brackets', [Pph21TerBracketController::class, 'index']);
    Route::get('pph21-ter-brackets/{pph21TerBracket}', [Pph21TerBracketController::class, 'show']);

    Route::get('pph21-progressive-brackets', [Pph21ProgressiveBracketController::class, 'index']);
    Route::get('pph21-progressive-brackets/{pph21ProgressiveBracket}', [Pph21ProgressiveBracketController::class, 'show']);

    Route::get('pph21-ptkp-configs', [Pph21PtkpConfigController::class, 'index']);
    Route::get('pph21-ptkp-configs/{pph21PtkpConfig}', [Pph21PtkpConfigController::class, 'show']);

    Route::get('bpjs-rate-configs', [BpjsRateConfigController::class, 'index']);
    Route::get('bpjs-rate-configs/{bpjsRateConfig}', [BpjsRateConfigController::class, 'show']);

    Route::post('payroll-rules/preview-tax', PayrollTaxPreviewController::class);
});

Route::middleware('permission:hr_payroll.edit,true')->group(function () {
    Route::post('payroll-components', [PayrollComponentController::class, 'store']);
    Route::put('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'update']);
    Route::delete('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'destroy']);

    Route::post('employee-salary-components', [EmployeeSalaryComponentController::class, 'store']);
    Route::put('employee-salary-components/{employeeSalaryComponent}', [EmployeeSalaryComponentController::class, 'update']);
    Route::delete('employee-salary-components/{employeeSalaryComponent}', [EmployeeSalaryComponentController::class, 'destroy']);

    Route::post('pph21-ter-brackets', [Pph21TerBracketController::class, 'store']);
    Route::put('pph21-ter-brackets/{pph21TerBracket}', [Pph21TerBracketController::class, 'update']);
    Route::delete('pph21-ter-brackets/{pph21TerBracket}', [Pph21TerBracketController::class, 'destroy']);

    Route::post('pph21-progressive-brackets', [Pph21ProgressiveBracketController::class, 'store']);
    Route::put('pph21-progressive-brackets/{pph21ProgressiveBracket}', [Pph21ProgressiveBracketController::class, 'update']);
    Route::delete('pph21-progressive-brackets/{pph21ProgressiveBracket}', [Pph21ProgressiveBracketController::class, 'destroy']);

    Route::post('pph21-ptkp-configs', [Pph21PtkpConfigController::class, 'store']);
    Route::put('pph21-ptkp-configs/{pph21PtkpConfig}', [Pph21PtkpConfigController::class, 'update']);
    Route::delete('pph21-ptkp-configs/{pph21PtkpConfig}', [Pph21PtkpConfigController::class, 'destroy']);

    Route::post('bpjs-rate-configs', [BpjsRateConfigController::class, 'store']);
    Route::put('bpjs-rate-configs/{bpjsRateConfig}', [BpjsRateConfigController::class, 'update']);
    Route::delete('bpjs-rate-configs/{bpjsRateConfig}', [BpjsRateConfigController::class, 'destroy']);
});
