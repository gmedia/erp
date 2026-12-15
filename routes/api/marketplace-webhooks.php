<?php

use App\Http\Controllers\Marketplace\MarketplaceWebhookController;
use Illuminate\Support\Facades\Route;

// Webhook marketplace publik (T6C-MKT-PR2, #1461): tanpa sesi, diverifikasi per koneksi oleh adapter.
Route::post('{connection}', [MarketplaceWebhookController::class, 'receive']);
