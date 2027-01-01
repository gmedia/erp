<?php

use App\Http\Controllers\PurchaseRfqController;
use Illuminate\Support\Facades\Route;

// Multi-supplier Request for Quotation (RFQ) & perbandingan penawaran (#2300).
// Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:purchase_rfq,true')->group(function () {
    Route::get('purchase-rfqs', [PurchaseRfqController::class, 'index'])
        ->name('purchase-rfqs.index');

    Route::get('purchase-rfqs/{purchaseRfq}', [PurchaseRfqController::class, 'show'])
        ->name('purchase-rfqs.show');

    Route::get('purchase-rfqs/{purchaseRfq}/comparison', [PurchaseRfqController::class, 'comparison'])
        ->name('purchase-rfqs.comparison');

    Route::post('purchase-rfqs', [PurchaseRfqController::class, 'store'])
        ->middleware('permission:purchase_rfq.create,true')
        ->name('purchase-rfqs.store');

    Route::put('purchase-rfqs/{purchaseRfq}', [PurchaseRfqController::class, 'update'])
        ->middleware('permission:purchase_rfq.edit,true')
        ->name('purchase-rfqs.update');

    Route::delete('purchase-rfqs/{purchaseRfq}', [PurchaseRfqController::class, 'destroy'])
        ->middleware('permission:purchase_rfq.delete,true')
        ->name('purchase-rfqs.destroy');

    Route::post('purchase-rfqs/{purchaseRfq}/send', [PurchaseRfqController::class, 'send'])
        ->middleware('permission:purchase_rfq.edit,true')
        ->name('purchase-rfqs.send');

    Route::post('purchase-rfqs/{purchaseRfq}/quotes', [PurchaseRfqController::class, 'recordQuote'])
        ->middleware('permission:purchase_rfq.edit,true')
        ->name('purchase-rfqs.quotes');

    Route::post('purchase-rfqs/{purchaseRfq}/award', [PurchaseRfqController::class, 'award'])
        ->middleware('permission:purchase_rfq.award,true')
        ->name('purchase-rfqs.award');

    Route::post('purchase-rfqs/{purchaseRfq}/cancel', [PurchaseRfqController::class, 'cancel'])
        ->middleware('permission:purchase_rfq.edit,true')
        ->name('purchase-rfqs.cancel');
});
