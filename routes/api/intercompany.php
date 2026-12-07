<?php

use App\Http\Controllers\Intercompany\IntercompanyEliminationRuleController;
use App\Http\Controllers\Intercompany\IntercompanyTransactionController;
use Illuminate\Support\Facades\Route;

// Transaksi antar perusahaan & aturan eliminasi (T4D-PR4, #1093). Parameter rute memakai ULID.
Route::middleware('permission:intercompany_transaction,true')->group(function () {
    // Rute statis WAJIB sebelum rute berparameter agar `reconciliation` tidak dibaca sebagai ULID.
    Route::get('intercompany-transactions/reconciliation', [IntercompanyTransactionController::class, 'reconciliation']);

    Route::get('intercompany-transactions', [IntercompanyTransactionController::class, 'index']);
    Route::get('intercompany-transactions/{intercompanyTransaction}', [IntercompanyTransactionController::class, 'show']);

    Route::post('intercompany-transactions', [IntercompanyTransactionController::class, 'store'])
        ->middleware('permission:intercompany_transaction.create,true');
    Route::put('intercompany-transactions/{intercompanyTransaction}', [IntercompanyTransactionController::class, 'update'])
        ->middleware('permission:intercompany_transaction.edit,true');
    Route::delete('intercompany-transactions/{intercompanyTransaction}', [IntercompanyTransactionController::class, 'destroy'])
        ->middleware('permission:intercompany_transaction.delete,true');

    Route::post('intercompany-transactions/{intercompanyTransaction}/submit', [IntercompanyTransactionController::class, 'submit'])
        ->middleware('permission:intercompany_transaction.create,true');
    Route::post('intercompany-transactions/{intercompanyTransaction}/approve', [IntercompanyTransactionController::class, 'approve'])
        ->middleware('permission:intercompany_transaction.approve,true');
    Route::post('intercompany-transactions/{intercompanyTransaction}/post', [IntercompanyTransactionController::class, 'post'])
        ->middleware('permission:intercompany_transaction.post,true');
    Route::post('intercompany-transactions/{intercompanyTransaction}/reverse', [IntercompanyTransactionController::class, 'reverse'])
        ->middleware('permission:intercompany_transaction.reverse,true');
    Route::post('intercompany-transactions/{intercompanyTransaction}/cancel', [IntercompanyTransactionController::class, 'cancel'])
        ->middleware('permission:intercompany_transaction.edit,true');

    Route::get('intercompany-elimination-rules', [IntercompanyEliminationRuleController::class, 'index']);
    Route::get('intercompany-elimination-rules/{intercompanyEliminationRule}', [IntercompanyEliminationRuleController::class, 'show']);
    Route::post('intercompany-elimination-rules', [IntercompanyEliminationRuleController::class, 'store'])
        ->middleware('permission:intercompany_transaction.create,true');
    Route::put('intercompany-elimination-rules/{intercompanyEliminationRule}', [IntercompanyEliminationRuleController::class, 'update'])
        ->middleware('permission:intercompany_transaction.edit,true');
    Route::delete('intercompany-elimination-rules/{intercompanyEliminationRule}', [IntercompanyEliminationRuleController::class, 'destroy'])
        ->middleware('permission:intercompany_transaction.delete,true');
});
