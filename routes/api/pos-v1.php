<?php

use App\Http\Controllers\Pos\V1\PosPkceAuthController;
use App\Http\Middleware\EnsurePosTerminalContext;
use Illuminate\Support\Facades\Route;

// POS native v1 (T6C-POS-PR4, #1248). Prefix `/api/pos/v1`. Handshake PKCE bersifat publik dengan
// limiter ketat; endpoint lain hanya untuk token terminal `pos:operate` (konteks dikunci dari PosTerminal).
Route::prefix('pos/v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::post('session', [PosPkceAuthController::class, 'session'])->middleware('throttle:20,1');
        Route::post('authorize', [PosPkceAuthController::class, 'authorizeSession'])->middleware('throttle:20,1');
        Route::post('exchange', [PosPkceAuthController::class, 'exchange'])->middleware('throttle:20,1');

        Route::middleware(['auth:sanctum', EnsurePosTerminalContext::class])->group(function () {
            Route::post('logout', [PosPkceAuthController::class, 'logout']);
            Route::post('logout-cashier', [PosPkceAuthController::class, 'logoutCashier']);
        });
    });
});
