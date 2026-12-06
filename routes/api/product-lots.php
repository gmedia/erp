<?php

use App\Http\Controllers\Wms\ProductLotController;
use Illuminate\Support\Facades\Route;

// Lot produk & traceability (T2B-PR3, #1014). Parameter rute memakai ULID (route key `ulid`).
// Rute statis `expiring` didaftarkan sebelum `{productLot}` agar tidak tertangkap binding.
Route::middleware('permission:product_lot,true')->group(function () {
    Route::get('product-lots', [ProductLotController::class, 'index']);
    Route::get('product-lots/expiring', [ProductLotController::class, 'expiring']);

    Route::post('product-lots', [ProductLotController::class, 'store'])
        ->middleware('permission:product_lot.create,true');

    Route::get('product-lots/{productLot}', [ProductLotController::class, 'show']);

    Route::put('product-lots/{productLot}', [ProductLotController::class, 'update'])
        ->middleware('permission:product_lot.edit,true');

    Route::get('product-lots/{productLot}/trace', [ProductLotController::class, 'trace']);
});
