<?php

use App\Http\Controllers\ItgcAudit\ItgcAuditController;
use Illuminate\Support\Facades\Route;

// Paket bukti audit ITGC 5-kontrol (T9C-PR5, #1686). URL publik memakai ULID.
Route::middleware(['auth:sanctum', 'permission:itgc_audit,true'])->group(function () {
    Route::get('itgc-audit', [ItgcAuditController::class, 'index']);
    Route::get('itgc-audit/{itgcAuditPackage}', [ItgcAuditController::class, 'show']);
    Route::post('itgc-audit/generate', [ItgcAuditController::class, 'generate'])
        ->middleware('permission:itgc_audit.generate,true');
    Route::get('itgc-audit/{itgcAuditPackage}/download', [ItgcAuditController::class, 'download'])
        ->middleware('permission:itgc_audit.export,true');
    Route::delete('itgc-audit/{itgcAuditPackage}', [ItgcAuditController::class, 'destroy'])
        ->middleware('permission:itgc_audit.delete,true');
});
