<?php

use App\Http\Controllers\RecurringDocumentController;
use Illuminate\Support\Facades\Route;

// Recurring Documents (#2353): Faktur Pelanggan (AR) dan Tagihan Pemasok (AP) berulang.
// Parameter rute memakai ULID (route key `ulid`); non-GET wajib izin strict.
Route::middleware('permission:recurring_document,true')->group(function () {
    Route::get('recurring-documents', [RecurringDocumentController::class, 'index']);
    Route::get('recurring-documents/{recurringDocument}', [RecurringDocumentController::class, 'show']);
    Route::get('recurring-documents/{recurringDocument}/runs', [RecurringDocumentController::class, 'runs']);

    Route::post('recurring-documents', [RecurringDocumentController::class, 'store'])
        ->middleware('permission:recurring_document.create,true');
    Route::put('recurring-documents/{recurringDocument}', [RecurringDocumentController::class, 'update'])
        ->middleware('permission:recurring_document.edit,true');
    Route::delete('recurring-documents/{recurringDocument}', [RecurringDocumentController::class, 'destroy'])
        ->middleware('permission:recurring_document.delete,true');
    Route::post('recurring-documents/{recurringDocument}/pause', [RecurringDocumentController::class, 'pause'])
        ->middleware('permission:recurring_document.edit,true');
    Route::post('recurring-documents/{recurringDocument}/resume', [RecurringDocumentController::class, 'resume'])
        ->middleware('permission:recurring_document.edit,true');
    Route::post('recurring-documents/{recurringDocument}/run-now', [RecurringDocumentController::class, 'runNow'])
        ->middleware('permission:recurring_document.run,true');
});
