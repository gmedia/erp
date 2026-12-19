<?php

use App\Http\Controllers\Tax\CoretaxExportController;
use App\Http\Controllers\Tax\PjapController;
use Illuminate\Support\Facades\Route;

// Ekspor Coretax (T1A-PR6). Route key ULID ({coretax_export_batch}, {coretax_export_template}).
Route::middleware('permission:coretax_export,true')->group(function () {
    Route::get('coretax-exports', [CoretaxExportController::class, 'index']);
    Route::get('coretax-exports/{coretax_export_batch}', [CoretaxExportController::class, 'show']);
    Route::get('coretax-exports/{coretax_export_batch}/download', [CoretaxExportController::class, 'download']);
    Route::post('coretax-exports/{coretax_export_batch}/validate', [CoretaxExportController::class, 'validateSchema']);

    Route::post('coretax-exports', [CoretaxExportController::class, 'store'])
        ->middleware('permission:coretax_export.create,true');

    Route::get('coretax-export-templates', [CoretaxExportController::class, 'templates']);
});

// Adapter PJAP opsional (T5B-PR11, #1303): nonaktif secara default, ekspor XML/CSV mandiri tetap
// jalur utama. Tidak ada endpoint webhook publik; status pengiriman dikembalikan sinkron.
Route::get('tax/pjap-config', [PjapController::class, 'showConfig'])
    ->middleware('permission:coretax_export,true');

Route::put('tax/pjap-config', [PjapController::class, 'updateConfig'])
    ->middleware('permission:coretax_export.create,true');

Route::post('coretax-exports/batches/{coretax_export_batch}/submit-pjap', [PjapController::class, 'submit'])
    ->middleware('permission:coretax_export.create,true');

Route::get('coretax-exports/batches/{coretax_export_batch}/pjap-submissions', [PjapController::class, 'submissions'])
    ->middleware('permission:coretax_export,true');

// Persetujuan U6 bersifat eksklusif: hanya pemegang tax_master.approve_u6 (bukan coretax_export).
Route::post('coretax-export-templates/{coretax_export_template}/approve-u6', [CoretaxExportController::class, 'approveTemplateU6'])
    ->middleware('permission:tax_master.approve_u6,true');
