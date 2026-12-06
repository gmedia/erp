<?php

use App\Http\Controllers\Wms\ProductSerialController;
use Illuminate\Support\Facades\Route;

// Serial produk & traceability (T2B-PR3, #1014). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:product_serial,true')->group(function () {
    Route::get('product-serials', [ProductSerialController::class, 'index']);
    Route::get('product-serials/{productSerial}', [ProductSerialController::class, 'show']);

    Route::put('product-serials/{productSerial}', [ProductSerialController::class, 'update'])
        ->middleware('permission:product_serial.edit,true');

    Route::get('product-serials/{productSerial}/trace', [ProductSerialController::class, 'trace']);
});
