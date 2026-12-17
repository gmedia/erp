<?php

use App\Http\Controllers\SupplierBillController;
use Illuminate\Support\Facades\Route;

// Three-way match PO-GR-Bill (T8A-PR2, #1640). URL publik SupplierBill memakai ULID.
Route::middleware('permission-any:three_way_match_policy,three_way_match_policy.manage')->group(function () {
    Route::get('three-way-match/policy', [SupplierBillController::class, 'showThreeWayMatchPolicy']);
    Route::put('three-way-match/policy', [SupplierBillController::class, 'updateThreeWayMatchPolicy'])
        ->middleware('permission:three_way_match_policy.manage,true');
});

Route::middleware('permission-any:supplier_bill,supplier_bill.approve_match_variance')->group(function () {
    Route::get('supplier-bills/{supplierBill}/match-exceptions', [SupplierBillController::class, 'matchExceptions']);
    Route::post('supplier-bills/{supplierBill}/approve-match-variance', [SupplierBillController::class, 'approveMatchVariance'])
        ->middleware('permission:supplier_bill.approve_match_variance,true');
});
