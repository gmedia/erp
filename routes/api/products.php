<?php

use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductVariantController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:product,true')->group(function () {
    Route::get('products', [ProductController::class, 'index']);

    Route::get('products/{product}', [ProductController::class, 'show']);

    Route::post('products', [ProductController::class, 'store'])
        ->middleware('permission:product.create,true');

    Route::put('products/{product}', [ProductController::class, 'update'])
        ->middleware('permission:product.edit,true');

    Route::delete('products/{product}', [ProductController::class, 'destroy'])
        ->middleware('permission:product.delete,true');

    // Membuat varian menambah produk baru sekaligus mengubah produk asalnya, jadi butuh kedua izin.
    Route::middleware(['permission:product.create,true', 'permission:product.edit,true'])->group(function () {
        Route::post('products/{product}/variants/preview', [ProductVariantController::class, 'preview']);
        Route::post('products/{product}/variants', [ProductVariantController::class, 'store']);
    });

    Route::post('products/export', [ProductController::class, 'export']);
    Route::post('products/import', [ProductController::class, 'import'])
        ->middleware('permission:product.create,true');
    Route::get('products/import/template', [ProductController::class, 'importTemplate'])
        ->middleware('permission:product.create,true');
});
