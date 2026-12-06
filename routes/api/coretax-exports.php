<?php

use App\Http\Controllers\Tax\CoretaxExportController;
use Illuminate\Support\Facades\Route;

// Ekspor Coretax (T1A-PR6). Route key ULID ({coretax_export_batch}, {coretax_export_template}).
Route::middleware('permission:coretax_export,true')->group(function () {
    Route::get('coretax-exports', [CoretaxExportController::class, 'index']);
    Route::get('coretax-exports/{coretax_export_batch}', [CoretaxExportController::class, 'show']);
    Route::get('coretax-exports/{coretax_export_batch}/download', [CoretaxExportController::class, 'download']);

    Route::post('coretax-exports', [CoretaxExportController::class, 'store'])
        ->middleware('permission:coretax_export.create,true');

    Route::get('coretax-export-templates', [CoretaxExportController::class, 'templates']);
});

// Persetujuan U6 bersifat eksklusif: hanya pemegang tax_master.approve_u6 (bukan coretax_export).
Route::post('coretax-export-templates/{coretax_export_template}/approve-u6', [CoretaxExportController::class, 'approveTemplateU6'])
    ->middleware('permission:tax_master.approve_u6,true');
