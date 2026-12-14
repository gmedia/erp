<?php

use App\Http\Controllers\GoodsReceiptController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:goods_receipt,true')->group(function () {
    Route::get('goods-receipts', [GoodsReceiptController::class, 'index']);
    Route::get('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'show']);
    Route::get('goods-receipts/{goodsReceipt}/item-options', [GoodsReceiptController::class, 'itemOptions']);
    Route::post('goods-receipts', [GoodsReceiptController::class, 'store'])
        ->middleware(['permission:goods_receipt.create,true', 'idempotent']);
    // Pilot idempotensi (T5C2-PR1, #1368): aktif hanya bila klien mengirim `Idempotency-Key`.
    Route::put('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'update'])
        ->middleware(['permission:goods_receipt.edit,true', 'idempotent']);
    Route::delete('goods-receipts/{goodsReceipt}', [GoodsReceiptController::class, 'destroy'])
        ->middleware('permission:goods_receipt.delete,true');
    Route::post('goods-receipts/export', [GoodsReceiptController::class, 'export']);
});
