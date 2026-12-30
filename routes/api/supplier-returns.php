<?php

use App\Http\Controllers\SupplierReturnController;
use App\Http\Controllers\Tax\SupplierReturnNotaReturController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:supplier_return,true')->group(function () {
    Route::get('supplier-returns', [SupplierReturnController::class, 'index']);
    Route::get('supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'show']);
    Route::post('supplier-returns', [SupplierReturnController::class, 'store'])
        ->middleware('permission:supplier_return.create,true');
    Route::put('supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'update'])
        ->middleware('permission:supplier_return.edit,true');
    Route::delete('supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'destroy'])
        ->middleware('permission:supplier_return.delete,true');
    Route::post('supplier-returns/export', [SupplierReturnController::class, 'export']);

    // Nota retur pembelian (#2252): izinnya sama dengan melihat dan membuat faktur pajak.
    Route::get('supplier-returns/{supplierReturn}/nota-retur', [SupplierReturnNotaReturController::class, 'show'])
        ->middleware('permission:tax_report,true');
    Route::post('supplier-returns/{supplierReturn}/nota-retur', [SupplierReturnNotaReturController::class, 'store'])
        ->middleware(['permission:tax_report,true', 'permission:tax_report.create,true']);
});
