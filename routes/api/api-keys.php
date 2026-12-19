<?php

use App\Http\Controllers\ApiKeyController;
use Illuminate\Support\Facades\Route;

// Admin API key terlingkup (T4E-PR1, #1088). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:api_key,true')->group(function () {
    // Spesifikasi OpenAPI 3.1 API eksternal v1 (T7B1-PR1, #1579). Harus sebelum `{apiKey}`.
    Route::get('api-keys/openapi.json', [ApiKeyController::class, 'openApiSpec']);

    // Paket integrator API eksternal v1 (V31-PR5, #1775). Harus sebelum `{apiKey}`; tanpa regex agar format invalid 422.
    Route::get('api-keys/integrator-pack/{format}', [ApiKeyController::class, 'integratorPack']);
    // Tangkap format traversal yang terdekode menjadi segmen tambahan (mis. `..%2Fetc`) agar tetap 422.
    Route::get('api-keys/integrator-pack/{format}/{rest}', [ApiKeyController::class, 'integratorPack'])
        ->where('rest', '.*');

    Route::get('api-keys', [ApiKeyController::class, 'index']);

    Route::get('api-keys/{apiKey}', [ApiKeyController::class, 'show']);

    Route::get('api-keys/{apiKey}/usage-logs', [ApiKeyController::class, 'usageLogs']);

    Route::post('api-keys', [ApiKeyController::class, 'store'])
        ->middleware('permission:api_key.create,true');

    Route::put('api-keys/{apiKey}', [ApiKeyController::class, 'update'])
        ->middleware('permission:api_key.edit,true');

    Route::post('api-keys/{apiKey}/rotate', [ApiKeyController::class, 'rotate'])
        ->middleware('permission:api_key.rotate,true');

    Route::post('api-keys/{apiKey}/revoke', [ApiKeyController::class, 'revoke'])
        ->middleware('permission:api_key.revoke,true');

    Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])
        ->middleware('permission:api_key.delete,true');
});
