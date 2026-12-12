<?php

use App\Http\Controllers\Manufacturing\SubcontractComponentIssueController;
use App\Http\Controllers\Manufacturing\SubcontractOrderController;
use Illuminate\Support\Facades\Route;

// Pesanan subkontrak (T6B-PR5, #1343). Parameter rute memakai ULID (route key `ulid`).
// Status tidak diubah lewat CRUD: hanya endpoint aksi (`release`/`issue`/`cancel`) yang boleh.
Route::middleware('permission:subcontract_order,true')->group(function () {
    Route::get('subcontract-orders', [SubcontractOrderController::class, 'index']);
    Route::get('subcontract-orders/{subcontractOrder:ulid}', [SubcontractOrderController::class, 'show']);

    Route::post('subcontract-orders', [SubcontractOrderController::class, 'store'])
        ->middleware('permission:subcontract_order.create,true');
    Route::put('subcontract-orders/{subcontractOrder:ulid}', [SubcontractOrderController::class, 'update'])
        ->middleware('permission:subcontract_order.edit,true');
    Route::delete('subcontract-orders/{subcontractOrder:ulid}', [SubcontractOrderController::class, 'destroy'])
        ->middleware('permission:subcontract_order.delete,true');

    Route::post('subcontract-orders/{subcontractOrder:ulid}/release', [SubcontractOrderController::class, 'release'])
        ->middleware('permission:subcontract_order.edit,true');
    Route::post('subcontract-orders/{subcontractOrder:ulid}/issue', [SubcontractOrderController::class, 'issue'])
        ->middleware('permission:subcontract_order.edit,true');
    Route::post('subcontract-orders/{subcontractOrder:ulid}/cancel', [SubcontractOrderController::class, 'cancel'])
        ->middleware('permission:subcontract_order.edit,true');
});

// Penerimaan barang jadi subkontrak (T6B-PR6, #1344): izin terpisah dari pesanan.
Route::middleware('permission:subcontract_goods_receipt,true')->group(function () {
    Route::post('subcontract-orders/{subcontractOrder:ulid}/receive', [SubcontractOrderController::class, 'receive']);
});

// Pengeluaran komponen subkontrak: hanya baca (ditulis lewat endpoint `issue` di atas).
Route::middleware('permission:subcontract_component_issue,true')->group(function () {
    Route::get('subcontract-component-issues', [SubcontractComponentIssueController::class, 'index']);
    Route::get('subcontract-component-issues/{subcontractComponentIssue:ulid}', [SubcontractComponentIssueController::class, 'show']);
});
