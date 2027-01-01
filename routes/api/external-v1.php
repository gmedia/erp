<?php

use App\Http\Controllers\ExternalV1\ExternalApiController;
use App\Http\Controllers\ExternalV1\ExternalOperationsApiController;
use App\Http\Controllers\ExternalV1\ExternalWriteApiController;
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

// Langganan, perintah produksi, dan proyek (T4E-PR3 #1122): scope granular per resource, identifier publik `ulid`.
Route::middleware('api.key:subscriptions:read')->group(function () {
    Route::get('subscriptions', [ExternalOperationsApiController::class, 'subscriptions']);
    Route::get('subscriptions/{ulid}', [ExternalOperationsApiController::class, 'subscription']);
});

Route::middleware('api.key:manufacturing:read')->group(function () {
    Route::get('production-orders', [ExternalOperationsApiController::class, 'productionOrders']);
    Route::get('production-orders/{ulid}', [ExternalOperationsApiController::class, 'productionOrder']);
});

Route::middleware('api.key:projects:read')->group(function () {
    Route::get('projects', [ExternalOperationsApiController::class, 'projects']);
    Route::get('projects/{ulid}', [ExternalOperationsApiController::class, 'project']);
});

// Endpoint tulis terlingkup (Issue #2306): scope opt-in `*:write`, Idempotency-Key wajib untuk POST
// dan didukung untuk PATCH. Kunci lama tetap baca-saja karena tidak memiliki scope tulis.
Route::middleware(['api.key:products:write', 'external.idempotent:required'])->group(function () {
    Route::post('products', [ExternalWriteApiController::class, 'storeProduct']);
});

Route::middleware(['api.key:products:write', 'external.idempotent:optional'])->group(function () {
    Route::patch('products/{code}', [ExternalWriteApiController::class, 'updateProduct'])->where('code', '[^/]+');
});

Route::middleware(['api.key:sales_orders:write', 'external.idempotent:required'])->group(function () {
    Route::post('sales-orders', [ExternalWriteApiController::class, 'storeSalesOrder']);
});
