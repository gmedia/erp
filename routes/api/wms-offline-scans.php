<?php

use App\Http\Controllers\Wms\WmsOfflineScanController;
use Illuminate\Support\Facades\Route;

// Sinkronisasi pemindaian RF WMS offline (Track 7C PR2, #1587).
// Menggunakan permission WMS existing agar operator gudang standar dapat menyinkronkan
// hasil pindai pick/putaway tanpa izin baru yang belum diberikan ke peran lama.
Route::middleware('permission-any:warehouse_pick_wave,warehouse_pick_wave.confirm_pick,warehouse_location,warehouse_putaway_rule,goods_receipt,product_lot,stock_monitor')
    ->group(function (): void {
        Route::post('wms/offline-scans', [WmsOfflineScanController::class, 'store'])
            ->name('wms.offline-scans.store');
        Route::post('wms/offline-scans/batch', [WmsOfflineScanController::class, 'batch'])
            ->name('wms.offline-scans.batch');
    });
