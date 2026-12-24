<?php

use App\Http\Controllers\ProductPriceController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:product_price,true')->group(function () {
    // Harus didaftarkan sebelum {product_price} agar tidak tertangkap sebagai ID.
    Route::get('product-prices/resolve', [ProductPriceController::class, 'resolve']);

    Route::get('product-prices', [ProductPriceController::class, 'index']);
    Route::get('product-prices/{product_price}', [ProductPriceController::class, 'show']);

    Route::post('product-prices', [ProductPriceController::class, 'store'])
        ->middleware('permission:product_price.create,true');
    Route::put('product-prices/{product_price}', [ProductPriceController::class, 'update'])
        ->middleware('permission:product_price.edit,true');
    Route::delete('product-prices/{product_price}', [ProductPriceController::class, 'destroy'])
        ->middleware('permission:product_price.delete,true');
    Route::post('product-prices/import', [ProductPriceController::class, 'import'])
        ->middleware('permission:product_price.create,true');
    Route::get('product-prices/import/template', [ProductPriceController::class, 'importTemplate'])
        ->middleware('permission:product_price.create,true');
});
