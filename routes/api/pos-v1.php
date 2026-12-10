<?php

use App\Http\Controllers\Pos\V1\PosOrderController;
use App\Http\Controllers\Pos\V1\PosOrderSyncController;
use App\Http\Controllers\Pos\V1\PosPaymentController;
use App\Http\Controllers\Pos\V1\PosPkceAuthController;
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
        Route::prefix('auth')->group(function () {
            Route::post('session', [PosPkceAuthController::class, 'session'])->middleware('throttle:pos-auth');
            Route::post('authorize', [PosPkceAuthController::class, 'authorizeSession'])->middleware('throttle:pos-auth');
            Route::post('exchange', [PosPkceAuthController::class, 'exchange'])->middleware('throttle:pos-auth');

            Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])->group(function () {
                Route::post('logout', [PosPkceAuthController::class, 'logout']);
                Route::post('logout-cashier', [PosPkceAuthController::class, 'logoutCashier']);
            });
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
        });
    });
