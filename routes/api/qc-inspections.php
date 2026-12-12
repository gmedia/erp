<?php

use App\Http\Controllers\Manufacturing\QcInspectionController;
use App\Http\Controllers\Manufacturing\QcInspectionPlanController;
use Illuminate\Support\Facades\Route;

// Rencana & catatan inspeksi mutu (T6B-PR3, #1334).
// Parameter rute memakai ULID (route key `ulid`); id numerik hanya untuk payload FK.
Route::middleware('permission:qc_inspection,true')->group(function () {
    Route::get('qc-inspection-plans', [QcInspectionPlanController::class, 'index']);
    Route::get('qc-inspection-plans/{qcInspectionPlan}', [QcInspectionPlanController::class, 'show']);

    Route::post('qc-inspection-plans', [QcInspectionPlanController::class, 'store'])
        ->middleware('permission:qc_inspection.create,true');
    Route::put('qc-inspection-plans/{qcInspectionPlan}', [QcInspectionPlanController::class, 'update'])
        ->middleware('permission:qc_inspection.edit,true');
    Route::delete('qc-inspection-plans/{qcInspectionPlan}', [QcInspectionPlanController::class, 'destroy'])
        ->middleware('permission:qc_inspection.delete,true');

    Route::get('qc-inspections', [QcInspectionController::class, 'index']);
    Route::get('qc-inspections/{qcInspection}', [QcInspectionController::class, 'show']);

    Route::post('qc-inspections', [QcInspectionController::class, 'store'])
        ->middleware('permission:qc_inspection.create,true');
    Route::put('qc-inspections/{qcInspection}', [QcInspectionController::class, 'update'])
        ->middleware('permission:qc_inspection.edit,true');
    Route::delete('qc-inspections/{qcInspection}', [QcInspectionController::class, 'destroy'])
        ->middleware('permission:qc_inspection.delete,true');
    Route::post('qc-inspections/{qcInspection}/record', [QcInspectionController::class, 'record'])
        ->middleware('permission:qc_inspection.edit,true');
});
