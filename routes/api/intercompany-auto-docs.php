<?php

use App\Http\Controllers\Intercompany\IntercompanyAutoDocLinkController;
use App\Http\Controllers\Intercompany\IntercompanyAutoDocRuleController;
use Illuminate\Support\Facades\Route;

// Dokumen otomatis antar perusahaan opt-in (#2310): aturan pairing + mirror draft + jejak audit.
// Izin memakai ulang `intercompany_transaction*` yang sudah ada (tanpa migrasi permission baru).
Route::middleware('permission:intercompany_transaction,true')->group(function () {
    Route::get('intercompany-auto-doc-rules', [IntercompanyAutoDocRuleController::class, 'index']);
    Route::get('intercompany-auto-doc-rules/{intercompanyAutoDocRule}', [IntercompanyAutoDocRuleController::class, 'show']);

    Route::post('intercompany-auto-doc-rules', [IntercompanyAutoDocRuleController::class, 'store'])
        ->middleware('permission:intercompany_transaction.create,true');
    Route::put('intercompany-auto-doc-rules/{intercompanyAutoDocRule}', [IntercompanyAutoDocRuleController::class, 'update'])
        ->middleware('permission:intercompany_transaction.edit,true');
    Route::delete('intercompany-auto-doc-rules/{intercompanyAutoDocRule}', [IntercompanyAutoDocRuleController::class, 'destroy'])
        ->middleware('permission:intercompany_transaction.delete,true');

    Route::post('intercompany-auto-doc-rules/{intercompanyAutoDocRule}/mirror-purchase-order', [IntercompanyAutoDocRuleController::class, 'mirrorPurchaseOrder'])
        ->middleware('permission:intercompany_transaction.create,true');
    Route::post('intercompany-auto-doc-rules/{intercompanyAutoDocRule}/mirror-customer-invoice', [IntercompanyAutoDocRuleController::class, 'mirrorCustomerInvoice'])
        ->middleware('permission:intercompany_transaction.create,true');

    Route::get('intercompany-auto-doc-links', [IntercompanyAutoDocLinkController::class, 'index']);
});
