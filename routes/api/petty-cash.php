<?php

use App\Http\Controllers\Treasury\PettyCashFundController;
use App\Http\Controllers\Treasury\PettyCashTransactionController;
use Illuminate\Support\Facades\Route;

// Kas kecil (T3B-PR1, #1036). Parameter rute memakai ULID (route key `ulid`). Data dibatasi cabang.
Route::middleware('permission:petty_cash,true')->group(function () {
    Route::get('petty-cash-funds', [PettyCashFundController::class, 'index']);
    Route::get('petty-cash-funds/{pettyCashFund}', [PettyCashFundController::class, 'show']);
    Route::get('petty-cash-funds/{pettyCashFund}/replenishment-summary', [PettyCashFundController::class, 'replenishmentSummary']);

    Route::post('petty-cash-funds', [PettyCashFundController::class, 'store'])
        ->middleware('permission:petty_cash.create,true');
    Route::put('petty-cash-funds/{pettyCashFund}', [PettyCashFundController::class, 'update'])
        ->middleware('permission:petty_cash.edit,true');
    Route::delete('petty-cash-funds/{pettyCashFund}', [PettyCashFundController::class, 'destroy'])
        ->middleware('permission:petty_cash.delete,true');

    Route::get('petty-cash-transactions', [PettyCashTransactionController::class, 'index']);
    Route::get('petty-cash-transactions/{pettyCashTransaction}', [PettyCashTransactionController::class, 'show']);

    Route::post('petty-cash-transactions', [PettyCashTransactionController::class, 'store'])
        ->middleware('permission:petty_cash.create,true');
    Route::put('petty-cash-transactions/{pettyCashTransaction}', [PettyCashTransactionController::class, 'update'])
        ->middleware('permission:petty_cash.edit,true');
    Route::delete('petty-cash-transactions/{pettyCashTransaction}', [PettyCashTransactionController::class, 'destroy'])
        ->middleware('permission:petty_cash.delete,true');

    Route::post('petty-cash-transactions/{pettyCashTransaction}/post', [PettyCashTransactionController::class, 'post'])
        ->middleware('permission:petty_cash.post,true');
    Route::post('petty-cash-transactions/{pettyCashTransaction}/cancel', [PettyCashTransactionController::class, 'cancel'])
        ->middleware('permission:petty_cash.cancel,true');
});
