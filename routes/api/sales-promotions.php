<?php

use App\Http\Controllers\SalesPromotionController;
use Illuminate\Support\Facades\Route;

// Deterministic Sales Promotions & Coupon Engine (#2302).
// Rute statis `/evaluate` didaftarkan sebelum `/{salesPromotion}`.
Route::middleware('permission:sales_promotion,true')->group(function () {
    Route::get('sales-promotions', [SalesPromotionController::class, 'index']);
    Route::post('sales-promotions/evaluate', [SalesPromotionController::class, 'evaluate'])
        ->middleware('permission:sales_promotion.create,true');
    Route::post('sales-promotions', [SalesPromotionController::class, 'store'])
        ->middleware('permission:sales_promotion.create,true');

    Route::get('sales-promotions/{salesPromotion}', [SalesPromotionController::class, 'show']);
    Route::put('sales-promotions/{salesPromotion}', [SalesPromotionController::class, 'update'])
        ->middleware('permission:sales_promotion.edit,true');
    Route::delete('sales-promotions/{salesPromotion}', [SalesPromotionController::class, 'destroy'])
        ->middleware('permission:sales_promotion.delete,true');

    Route::get('sales-promotions/{salesPromotion}/coupons', [SalesPromotionController::class, 'coupons']);
    Route::post('sales-promotions/{salesPromotion}/coupons', [SalesPromotionController::class, 'storeCoupon'])
        ->middleware('permission:sales_promotion.edit,true');
    Route::patch('sales-promotions/{salesPromotion}/coupons/{coupon}', [SalesPromotionController::class, 'updateCoupon'])
        ->middleware('permission:sales_promotion.edit,true');

    Route::post('sales-promotions/{salesPromotion}/redeem', [SalesPromotionController::class, 'redeem'])
        ->middleware('permission:sales_promotion.redeem,true');
    Route::get('sales-promotions/{salesPromotion}/redemptions', [SalesPromotionController::class, 'redemptions']);
});
