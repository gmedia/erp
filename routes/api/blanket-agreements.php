<?php

use App\Http\Controllers\BlanketPurchaseAgreementController;
use Illuminate\Support\Facades\Route;

// Blanket Purchase Agreements / Blanket PO & Supplier Contracts (#2304).
// Parameter rute memakai ULID (route key `ulid`); non-GET wajib izin strict.
Route::middleware('permission:blanket_agreement,true')->group(function () {
    Route::get('blanket-agreements', [BlanketPurchaseAgreementController::class, 'index']);
    Route::get('blanket-agreements/{blanketAgreement}', [BlanketPurchaseAgreementController::class, 'show']);
    Route::get('blanket-agreements/{blanketAgreement}/releases', [BlanketPurchaseAgreementController::class, 'releases']);

    Route::post('blanket-agreements', [BlanketPurchaseAgreementController::class, 'store'])
        ->middleware('permission:blanket_agreement.create,true');
    Route::put('blanket-agreements/{blanketAgreement}', [BlanketPurchaseAgreementController::class, 'update'])
        ->middleware('permission:blanket_agreement.edit,true');
    Route::delete('blanket-agreements/{blanketAgreement}', [BlanketPurchaseAgreementController::class, 'destroy'])
        ->middleware('permission:blanket_agreement.delete,true');
    Route::post('blanket-agreements/{blanketAgreement}/activate', [BlanketPurchaseAgreementController::class, 'activate'])
        ->middleware('permission:blanket_agreement.activate,true');
    Route::post('blanket-agreements/{blanketAgreement}/release', [BlanketPurchaseAgreementController::class, 'release'])
        ->middleware('permission:blanket_agreement.release,true');
    Route::post('blanket-agreements/{blanketAgreement}/close', [BlanketPurchaseAgreementController::class, 'close'])
        ->middleware('permission:blanket_agreement.close,true');
});
