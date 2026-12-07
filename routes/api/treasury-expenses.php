<?php

use App\Http\Controllers\Treasury\CashAdvanceController;
use App\Http\Controllers\Treasury\EmployeeSelfServiceController;
use App\Http\Controllers\Treasury\ExpenseClaimController;
use Illuminate\Support\Facades\Route;

// Uang muka karyawan & klaim beban (T3B-PR2, #1049). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:cash_advance,true')->group(function () {
    Route::get('cash-advances', [CashAdvanceController::class, 'index']);
    Route::get('cash-advances/{cashAdvance}', [CashAdvanceController::class, 'show']);

    Route::post('cash-advances', [CashAdvanceController::class, 'store'])
        ->middleware('permission:cash_advance.create,true');
    Route::put('cash-advances/{cashAdvance}', [CashAdvanceController::class, 'update'])
        ->middleware('permission:cash_advance.edit,true');
    Route::delete('cash-advances/{cashAdvance}', [CashAdvanceController::class, 'destroy'])
        ->middleware('permission:cash_advance.delete,true');

    Route::post('cash-advances/{cashAdvance}/submit', [CashAdvanceController::class, 'submit'])
        ->middleware('permission:cash_advance.create,true');
    Route::post('cash-advances/{cashAdvance}/disburse', [CashAdvanceController::class, 'disburse'])
        ->middleware('permission:cash_advance.disburse,true');
    Route::post('cash-advances/{cashAdvance}/return-excess', [CashAdvanceController::class, 'returnExcess'])
        ->middleware('permission:cash_advance.settle,true');
    Route::post('cash-advances/{cashAdvance}/cancel', [CashAdvanceController::class, 'cancel'])
        ->middleware('permission:cash_advance.cancel,true');
});

Route::middleware('permission:expense_claim,true')->group(function () {
    Route::get('expense-claims', [ExpenseClaimController::class, 'index']);
    Route::get('expense-claims/{expenseClaim}', [ExpenseClaimController::class, 'show']);

    Route::post('expense-claims', [ExpenseClaimController::class, 'store'])
        ->middleware('permission:expense_claim.create,true');
    Route::delete('expense-claims/{expenseClaim}', [ExpenseClaimController::class, 'destroy'])
        ->middleware('permission:expense_claim.delete,true');

    Route::post('expense-claims/{expenseClaim}/submit', [ExpenseClaimController::class, 'submit'])
        ->middleware('permission:expense_claim.create,true');
    Route::post('expense-claims/{expenseClaim}/post', [ExpenseClaimController::class, 'post'])
        ->middleware('permission:expense_claim.post,true');
    Route::post('expense-claims/{expenseClaim}/pay', [ExpenseClaimController::class, 'pay'])
        ->middleware('permission:expense_claim.pay,true');
    Route::post('expense-claims/{expenseClaim}/cancel', [ExpenseClaimController::class, 'cancel'])
        ->middleware('permission:expense_claim.cancel,true');
});

// Self-service karyawan (ESS). Hanya dokumen milik karyawan yang sedang login; lintas kepemilikan -> 404.
Route::middleware('permission:ess,true')->prefix('ess')->group(function () {
    Route::get('cash-advances', [EmployeeSelfServiceController::class, 'indexCashAdvances']);
    Route::post('cash-advances', [EmployeeSelfServiceController::class, 'storeCashAdvance']);
    Route::post('cash-advances/{cashAdvance}/submit', [EmployeeSelfServiceController::class, 'submitCashAdvance']);
    Route::post('cash-advances/{cashAdvance}/cancel', [EmployeeSelfServiceController::class, 'cancelCashAdvance']);

    Route::get('expense-claims', [EmployeeSelfServiceController::class, 'indexExpenseClaims']);
    Route::post('expense-claims', [EmployeeSelfServiceController::class, 'storeExpenseClaim']);
    Route::post('expense-claims/{expenseClaim}/submit', [EmployeeSelfServiceController::class, 'submitExpenseClaim']);
    Route::post('expense-claims/{expenseClaim}/cancel', [EmployeeSelfServiceController::class, 'cancelExpenseClaim']);
});
