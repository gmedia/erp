<?php

use App\Http\Controllers\ExternalV1\ExternalApiController;
use Illuminate\Support\Facades\Route;

// API eksternal v1 (read-only, API key terlingkup; T4E-PR1 #1088). Dimuat di routes/api.php dengan
// prefix `external/v1` TANPA `throttle:api` (limiter per-key ada di middleware `api.key`).
// Parameter `{code}`/`{ulid}`/`{invoiceNumber}` adalah identifier non-PII, bukan PK numerik.
Route::middleware('api.key:products:read')->group(function () {
    Route::get('products', [ExternalApiController::class, 'products']);
    Route::get('products/{code}', [ExternalApiController::class, 'product'])->where('code', '[^/]+');
});

Route::middleware('api.key:sales_orders:read')->group(function () {
    Route::get('sales-orders', [ExternalApiController::class, 'salesOrders']);
    Route::get('sales-orders/{ulid}', [ExternalApiController::class, 'salesOrder']);
});

Route::middleware('api.key:customer_invoices:read')->group(function () {
    Route::get('customer-invoices', [ExternalApiController::class, 'customerInvoices']);
    Route::get('customer-invoices/{invoiceNumber}', [ExternalApiController::class, 'customerInvoice'])
        ->where('invoiceNumber', '[^/]+');
});

Route::middleware('api.key:stock:read')->group(function () {
    Route::get('stock-on-hand', [ExternalApiController::class, 'stockOnHand']);
});
