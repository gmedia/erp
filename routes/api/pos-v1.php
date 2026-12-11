<?php

use App\Http\Controllers\Pos\V1\PosBootstrapController;
use App\Http\Controllers\Pos\V1\PosCatalogController;
use App\Http\Controllers\Pos\V1\PosOrderController;
use App\Http\Controllers\Pos\V1\PosOrderSyncController;
use App\Http\Controllers\Pos\V1\PosPaymentController;
use App\Http\Controllers\Pos\V1\PosPkceAuthController;
use App\Http\Controllers\Pos\V1\PosRefundVoidController;
use App\Http\Controllers\Pos\V1\PosShiftController;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Middleware\ResolveCompanyContext;
use Illuminate\Support\Facades\Route;

// POS native v1 (T6C-POS-PR4, #1248). Prefix `/api/pos/v1`. Handshake PKCE bersifat publik dengan
// limiter ketat; endpoint lain hanya untuk token terminal `pos:operate` (konteks dikunci dari PosTerminal).
// ResolveCompanyContext dikecualikan: header `X-Company-Id` basi tidak boleh memicu 403 sebelum
// EnsurePosTerminalContext mengunci konteks dari record terminal.
Route::prefix('pos/v1')
    ->withoutMiddleware(ResolveCompanyContext::class)
    ->group(function () {
        // Bootstrap white-label publik pra-login (T6C-POS-PR5, #1252).
        Route::get('bootstrap', [PosBootstrapController::class, 'bootstrap'])->middleware('throttle:pos-bootstrap');

        Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])->group(function () {
            Route::get('profile', [PosBootstrapController::class, 'profile']);
            Route::get('cashiers', [PosBootstrapController::class, 'cashiers']);
            Route::post('device-info', [PosBootstrapController::class, 'deviceInfo']);
            Route::get('app-version', [PosBootstrapController::class, 'appVersion']);
            Route::get('settings/payment-proof', [PosBootstrapController::class, 'paymentProofSetting']);
            Route::get('settings/receipt', [PosBootstrapController::class, 'receiptSetting']);
            Route::get('settings/receipt-components', [PosBootstrapController::class, 'receiptComponents']);

            Route::get('products', [PosCatalogController::class, 'products']);
            Route::get('product-categories', [PosCatalogController::class, 'categories']);
            Route::get('charges-and-taxes', [PosCatalogController::class, 'chargesAndTaxes']);
            Route::get('orders/applicable-charges', [PosCatalogController::class, 'applicableCharges']);
            Route::get('payment-methods', [PosCatalogController::class, 'paymentMethods']);
        });

        Route::prefix('auth')->group(function () {
            Route::post('session', [PosPkceAuthController::class, 'session'])->middleware('throttle:pos-auth');
            Route::post('authorize', [PosPkceAuthController::class, 'authorizeSession'])->middleware('throttle:pos-auth');
            Route::post('exchange', [PosPkceAuthController::class, 'exchange'])->middleware('throttle:pos-auth');

            Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])->group(function () {
                Route::post('logout', [PosPkceAuthController::class, 'logout']);
                Route::post('logout-cashier', [PosPkceAuthController::class, 'logoutCashier']);
            });
        });

        // Shift kasir, mutasi kas laci, dan X-Report/Z-Report (T6C-POS-PR6, #1255). Konteks terminal
        // dikunci dari token; shift/mutasi milik perusahaan atau terminal lain dijawab uniform 404.
        Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])->group(function () {
            Route::get('shifts', [PosShiftController::class, 'index']);
            Route::post('shifts', [PosShiftController::class, 'store']);
            Route::get('shifts/{posShift}', [PosShiftController::class, 'show']);
            Route::patch('shifts/{posShift}', [PosShiftController::class, 'update']);
            Route::get('shifts/{posShift}/summary', [PosShiftController::class, 'summary']);
            Route::get('cash-movements', [PosShiftController::class, 'cashMovements']);
            Route::post('cash-movements', [PosShiftController::class, 'storeCashMovement']);
        });

        // Pesanan & pembayaran (T6C-POS-PR7, #1256). `open-bills` didaftarkan sebelum `{posOrder}` agar
        // tidak tertangkap sebagai ULID. Konteks tenant selalu dari terminal pada token.
        Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class, 'throttle:120,1'])->group(function () {
            Route::get('orders', [PosOrderController::class, 'index']);
            Route::post('orders', [PosOrderController::class, 'store']);
            Route::post('orders/sync', [PosOrderSyncController::class, 'sync']);
            Route::post('orders/open-bills/sync', [PosOrderSyncController::class, 'syncOpenBills']);
            Route::get('orders/open-bills', [PosOrderController::class, 'openBills']);
            Route::get('orders/{posOrder}', [PosOrderController::class, 'show']);
            Route::patch('orders/{posOrder}', [PosOrderController::class, 'update']);
            Route::get('orders/{posOrder}/receipt', [PosOrderController::class, 'receipt']);
            Route::get('orders/{posOrder}/payment-status', [PosOrderController::class, 'paymentStatus']);
            Route::post('orders/{posOrder}/payments', [PosPaymentController::class, 'store']);
            Route::post('payments/{posPayment}/proof', [PosPaymentController::class, 'attachProof']);

            // Void & refund ber-SoD supervisor (T6C-POS-PR9, #1260). Master alasan data-driven per
            // perusahaan; seluruh aksi memakai ULID pesanan dan konteks terminal pada token.
            Route::get('reasons/cancel', [PosRefundVoidController::class, 'cancelReasons']);
            Route::get('reasons/refund', [PosRefundVoidController::class, 'refundReasons']);
            Route::post('orders/{posOrder}/cancel', [PosRefundVoidController::class, 'cancel']);
            Route::get('orders/{posOrder}/refunds', [PosRefundVoidController::class, 'index']);
            Route::post('orders/{posOrder}/refunds', [PosRefundVoidController::class, 'store']);
        });
    });
