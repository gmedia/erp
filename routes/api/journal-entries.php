<?php

use App\Http\Controllers\JournalEntryController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:journal_entry,true')->group(function () {
    Route::get('journal-entries', [JournalEntryController::class, 'index']);

    Route::get('journal-entries/{journal_entry}', [JournalEntryController::class, 'show']);

    Route::post('journal-entries', [JournalEntryController::class, 'store'])
        ->middleware('permission:journal_entry.create,true');

    Route::put('journal-entries/{journal_entry}', [JournalEntryController::class, 'update'])
        ->middleware('permission:journal_entry.edit,true');

    Route::delete('journal-entries/{journal_entry}', [JournalEntryController::class, 'destroy'])
        ->middleware('permission:journal_entry.delete,true');

    // Pembalik langsung berstatus posted, jadi izinnya sama dengan posting jurnal (SoD: pembuat draf bukan pemosting).
    Route::post('journal-entries/{journal_entry}/reverse', [JournalEntryController::class, 'reverse'])
        ->middleware('permission:posting_journal.edit,true');

    // Lampiran boleh diubah pada status apa pun, termasuk posted: nilai jurnal tidak tersentuh (#2075).
    Route::get('journal-entries/{journal_entry}/attachment', [JournalEntryController::class, 'downloadAttachment']);
    Route::post('journal-entries/{journal_entry}/attachment', [JournalEntryController::class, 'storeAttachment'])
        ->middleware('permission:journal_entry.edit,true');
    Route::delete('journal-entries/{journal_entry}/attachment', [JournalEntryController::class, 'destroyAttachment'])
        ->middleware('permission:journal_entry.edit,true');

    Route::post('journal-entries/export', [JournalEntryController::class, 'export']);
});
