<?php

use App\Http\Controllers\DocumentSequenceController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:document_sequence,true')->group(function () {
    // Didaftarkan sebelum resource agar tidak tertangkap oleh {documentSequence}.
    Route::post('document-sequences/preview', [DocumentSequenceController::class, 'preview']);

    Route::get('document-sequences', [DocumentSequenceController::class, 'index']);

    Route::get('document-sequences/{documentSequence}', [DocumentSequenceController::class, 'show']);

    Route::post('document-sequences', [DocumentSequenceController::class, 'store'])
        ->middleware('permission:document_sequence.create,true');

    Route::put('document-sequences/{documentSequence}', [DocumentSequenceController::class, 'update'])
        ->middleware('permission:document_sequence.edit,true');

    Route::delete('document-sequences/{documentSequence}', [DocumentSequenceController::class, 'destroy'])
        ->middleware('permission:document_sequence.delete,true');
});
