<?php

use App\Http\Controllers\Wms\WmsBarcodeLookupController;
use Illuminate\Support\Facades\Route;

// Pencarian barcode mobile gudang (T2B-PR3, #1014). Otorisasi (salah satu dari lima permission WMS)
// dilakukan di controller agar satu endpoint bisa diakses lebih dari satu permission.
Route::get('wms/barcode-lookup', [WmsBarcodeLookupController::class, 'lookup']);
