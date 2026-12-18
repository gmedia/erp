<?php

use App\Http\Controllers\AccountingBooks\AccountingBookController;
use Illuminate\Support\Facades\Route;

// Buku akuntansi paralel & laporan jembatan multi-buku (T9A-PR3, #1693). URL publik memakai ULID.
Route::middleware(['auth:sanctum', 'permission:accounting_book,true'])->group(function () {
    Route::get('accounting-books', [AccountingBookController::class, 'index']);
    Route::get('accounting-books/bridge-report', [AccountingBookController::class, 'bridgeReport']);
    Route::get('accounting-books/{accountingBook}', [AccountingBookController::class, 'show']);

    Route::post('accounting-books', [AccountingBookController::class, 'store'])
        ->middleware('permission:accounting_book.create,true');
    Route::put('accounting-books/{accountingBook}', [AccountingBookController::class, 'update'])
        ->middleware('permission:accounting_book.edit,true');
    Route::delete('accounting-books/{accountingBook}', [AccountingBookController::class, 'destroy'])
        ->middleware('permission:accounting_book.delete,true');
});
