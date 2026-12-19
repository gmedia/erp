<?php

use App\Http\Controllers\Wms\WmsOfflineScanController;
use Illuminate\Support\Facades\Route;

// Sinkronisasi pemindaian RF WMS offline (Track 7C PR2, #1587).
// Hanya izin tulis WMS yang boleh memicu mutasi stok; izin baca-saja (stock_monitor,
// product_lot, warehouse_location) tidak boleh mengakses endpoint mutasi.
Route::middleware('permission-any:warehouse_pick_wave.confirm_pick,goods_receipt.create,goods_receipt.edit,warehouse_putaway_rule.create,warehouse_putaway_rule.edit,warehouse_putaway_rule.manage,stock_adjustment.create,stock_adjustment.edit,stock_transfer.create,stock_transfer.edit')
    ->group(function (): void {
        Route::post('wms/offline-scans', [WmsOfflineScanController::class, 'store'])
            ->name('wms.offline-scans.store');
        Route::post('wms/offline-scans/batch', [WmsOfflineScanController::class, 'batch'])
            ->name('wms.offline-scans.batch');
    });
