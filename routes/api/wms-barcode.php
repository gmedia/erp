<?php

use App\Http\Controllers\Wms\WmsBarcodeLookupController;
use App\Http\Controllers\Wms\WmsLabelController;
use Illuminate\Support\Facades\Route;

// Pencarian barcode mobile gudang (T2B-PR3, #1014). Otorisasi (salah satu dari lima permission WMS)
// dilakukan di controller agar satu endpoint bisa diakses lebih dari satu permission.
Route::get('wms/barcode-lookup', [WmsBarcodeLookupController::class, 'lookup']);

// Label ZPL II bin/lot (T7C-PR3, #1583). Permission memakai izin WMS/inventori yang sudah ada.
Route::middleware('permission-any:warehouse_location,product_lot,product_serial,stock_monitor,goods_receipt,delivery_order')->group(function () {
    Route::get('wms/labels', [WmsLabelController::class, 'index'])->name('wms.labels.index');
    Route::get('wms/labels/bin/{warehouseBin}', [WmsLabelController::class, 'binLabel'])->name('wms.labels.bin');
    Route::get('wms/labels/bins/{warehouseBin}', [WmsLabelController::class, 'binLabel'])->name('wms.labels.bins');
    Route::get('wms/labels/lot/{productLot}', [WmsLabelController::class, 'lotLabel'])->name('wms.labels.lot');
    Route::get('wms/labels/lots/{productLot}', [WmsLabelController::class, 'lotLabel'])->name('wms.labels.lots');
});
