<?php

use App\Http\Controllers\Treasury\ExpenseCategoryController;
use Illuminate\Support\Facades\Route;

// Kategori beban kas kecil & klaim (T3B-PR1, #1036). Parameter rute memakai ULID (route key `ulid`).
// Daftar (index) juga dibutuhkan pemilih kategori pada form klaim beban/kas kecil, termasuk user ESS-only.
Route::get('expense-categories', [ExpenseCategoryController::class, 'index'])
    ->middleware('permission-any:expense_category,expense_claim,expense_claim.create,petty_cash,petty_cash.create,ess');

Route::middleware('permission:expense_category,true')->group(function () {
    Route::get('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'show']);

    Route::post('expense-categories', [ExpenseCategoryController::class, 'store'])
        ->middleware('permission:expense_category.create,true');
    Route::put('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])
        ->middleware('permission:expense_category.edit,true');
    Route::delete('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy'])
        ->middleware('permission:expense_category.delete,true');
});
