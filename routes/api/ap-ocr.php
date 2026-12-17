<?php

use App\Http\Controllers\SupplierBillOcrController;
use Illuminate\Support\Facades\Route;

// AP OCR (T8A-PR3b, #1650). URL publik SupplierBillOcrJob memakai ULID.
Route::middleware('permission:supplier_bill.ocr,true')->group(function () {
    Route::get('supplier-bill-ocr-jobs', [SupplierBillOcrController::class, 'index']);
    Route::post('supplier-bill-ocr-jobs', [SupplierBillOcrController::class, 'store']);
    Route::get('supplier-bill-ocr-jobs/{supplierBillOcrJob}', [SupplierBillOcrController::class, 'show']);
    Route::post('supplier-bill-ocr-jobs/{supplierBillOcrJob}/create-draft-bill', [SupplierBillOcrController::class, 'createDraftBill'])
        ->middleware('permission:supplier_bill.create,true');
});
