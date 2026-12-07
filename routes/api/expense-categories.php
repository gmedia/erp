<?php

use App\Http\Controllers\Treasury\ExpenseCategoryController;
use Illuminate\Support\Facades\Route;

// Kategori beban kas kecil & klaim (T3B-PR1, #1036). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:expense_category,true')->group(function () {
    Route::get('expense-categories', [ExpenseCategoryController::class, 'index']);
    Route::get('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'show']);

    Route::post('expense-categories', [ExpenseCategoryController::class, 'store'])
        ->middleware('permission:expense_category.create,true');
    Route::put('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])
        ->middleware('permission:expense_category.edit,true');
    Route::delete('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy'])
        ->middleware('permission:expense_category.delete,true');
});
