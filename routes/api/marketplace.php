<?php

use App\Http\Controllers\Marketplace\MarketplaceConnectionController;
use App\Http\Controllers\Marketplace\MarketplaceProductMappingController;
use App\Http\Controllers\Marketplace\MarketplaceSyncController;
use App\Http\Controllers\Marketplace\MarketplaceSyncLogController;
use Illuminate\Support\Facades\Route;

// Koneksi marketplace (T6C-MKT-PR3, #1462). URL publik memakai ULID (`{connection}`, `{mapping}`).
Route::middleware('permission:marketplace_connection,true')->group(function () {
    Route::get('marketplace/connections', [MarketplaceConnectionController::class, 'index']);
    Route::get('marketplace/connections/{connection}', [MarketplaceConnectionController::class, 'show']);

    Route::post('marketplace/connections', [MarketplaceConnectionController::class, 'store'])
        ->middleware('permission:marketplace_connection.create,true');
    Route::put('marketplace/connections/{connection}', [MarketplaceConnectionController::class, 'update'])
        ->middleware('permission:marketplace_connection.edit,true');
    Route::patch('marketplace/connections/{connection}', [MarketplaceConnectionController::class, 'update'])
        ->middleware('permission:marketplace_connection.edit,true');
    Route::delete('marketplace/connections/{connection}', [MarketplaceConnectionController::class, 'destroy'])
        ->middleware('permission:marketplace_connection.delete,true');
    Route::post('marketplace/connections/{connection}/test-connection', [MarketplaceConnectionController::class, 'testConnection'])
        ->middleware('permission:marketplace_connection.edit,true');

    Route::get('marketplace/connections/{connection}/product-mappings', [MarketplaceProductMappingController::class, 'index']);
    Route::post('marketplace/connections/{connection}/product-mappings', [MarketplaceProductMappingController::class, 'store'])
        ->middleware('permission:marketplace_connection.create,true');
    Route::put('marketplace/connections/{connection}/product-mappings/{mapping}', [MarketplaceProductMappingController::class, 'update'])
        ->middleware('permission:marketplace_connection.edit,true');
    Route::patch('marketplace/connections/{connection}/product-mappings/{mapping}', [MarketplaceProductMappingController::class, 'update'])
        ->middleware('permission:marketplace_connection.edit,true');
    Route::delete('marketplace/connections/{connection}/product-mappings/{mapping}', [MarketplaceProductMappingController::class, 'destroy'])
        ->middleware('permission:marketplace_connection.delete,true');

    Route::get('marketplace/connections/{connection}/sync-logs', [MarketplaceSyncLogController::class, 'index']);

    Route::post('marketplace/connections/{connection}/sync-stock', [MarketplaceSyncController::class, 'syncStock'])
        ->middleware('permission:marketplace_connection.sync,true');
    Route::post('marketplace/connections/{connection}/sync-prices', [MarketplaceSyncController::class, 'syncPrices'])
        ->middleware('permission:marketplace_connection.sync,true');
    Route::post('marketplace/connections/{connection}/sync-orders', [MarketplaceSyncController::class, 'syncOrders'])
        ->middleware('permission:marketplace_connection.sync,true');
});
