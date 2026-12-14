<?php

use App\Http\Controllers\Performance\AppraisalCycleController;
use App\Http\Controllers\Performance\EmployeeAppraisalController;
use App\Http\Controllers\Performance\KpiIndicatorController;
use Illuminate\Support\Facades\Route;

// Penilaian kinerja & KPI (T6D-PR3, #1393). Baca = `performance`; tulis = `performance.<area>.<aksi>`.
// Akses data penilaian dibatasi per pemirsa di controller/resource (karyawan, reviewer, HR ber-izin).

Route::middleware('permission:performance,true')->group(function () {
    Route::get('appraisal-cycles', [AppraisalCycleController::class, 'index']);
    Route::get('appraisal-cycles/{appraisal_cycle}', [AppraisalCycleController::class, 'show']);
    Route::post('appraisal-cycles', [AppraisalCycleController::class, 'store'])->middleware('permission:performance.cycle.create,true');
    Route::match(['put', 'patch'], 'appraisal-cycles/{appraisal_cycle}', [AppraisalCycleController::class, 'update'])->middleware('permission:performance.cycle.edit,true');
    Route::delete('appraisal-cycles/{appraisal_cycle}', [AppraisalCycleController::class, 'destroy'])->middleware('permission:performance.cycle.delete,true');
    Route::post('appraisal-cycles/{appraisal_cycle}/activate', [AppraisalCycleController::class, 'activate'])->middleware('permission:performance.cycle.edit,true');
    Route::post('appraisal-cycles/{appraisal_cycle}/close', [AppraisalCycleController::class, 'close'])->middleware('permission:performance.cycle.edit,true');

    Route::get('kpi-indicators', [KpiIndicatorController::class, 'index']);
    Route::get('kpi-indicators/{kpi_indicator}', [KpiIndicatorController::class, 'show']);
    Route::post('kpi-indicators', [KpiIndicatorController::class, 'store'])->middleware('permission:performance.indicator.create,true');
    Route::match(['put', 'patch'], 'kpi-indicators/{kpi_indicator}', [KpiIndicatorController::class, 'update'])->middleware('permission:performance.indicator.edit,true');
    Route::delete('kpi-indicators/{kpi_indicator}', [KpiIndicatorController::class, 'destroy'])->middleware('permission:performance.indicator.delete,true');

    Route::get('employee-appraisals', [EmployeeAppraisalController::class, 'index']);
    Route::get('employee-appraisals/{employee_appraisal}', [EmployeeAppraisalController::class, 'show']);
    Route::post('employee-appraisals', [EmployeeAppraisalController::class, 'store'])->middleware('permission:performance.appraisal.create,true');
    Route::match(['put', 'patch'], 'employee-appraisals/{employee_appraisal}', [EmployeeAppraisalController::class, 'update'])->middleware('permission:performance.appraisal.edit,true');
    Route::delete('employee-appraisals/{employee_appraisal}', [EmployeeAppraisalController::class, 'destroy'])->middleware('permission:performance.appraisal.delete,true');
    Route::post('employee-appraisals/{employee_appraisal}/submit', [EmployeeAppraisalController::class, 'submit'])->middleware('permission:performance.appraisal.edit,true');
    // Kalibrasi dibuka untuk reviewer yang ditetapkan (tanpa izin edit HR); otorisasi sebenarnya ada di aksi
    // (reviewer atau HR ber-izin, dan bukan karyawan yang dinilai).
    Route::post('employee-appraisals/{employee_appraisal}/calibrate', [EmployeeAppraisalController::class, 'calibrate']);
    Route::post('employee-appraisals/{employee_appraisal}/finalize', [EmployeeAppraisalController::class, 'finalize'])->middleware('permission:performance.appraisal.edit,true');
});
