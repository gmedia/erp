<?php

use App\Http\Controllers\Banking\SnapBiWebhookController;
use Illuminate\Support\Facades\Route;

// Webhook pembayaran VA SNAP BI (T7B2-PR3, #1622). Publik, diautentikasi kriptografis per koneksi.
Route::post('{connection:ulid}/va-payment', SnapBiWebhookController::class);
