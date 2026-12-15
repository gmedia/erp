<?php

use App\Http\Controllers\Crm\OmnichannelWebhookController;
use Illuminate\Support\Facades\Route;

// Webhook omnichannel publik (T6C-CRM-PR3, #1454): tanpa sesi, diverifikasi per kanal oleh adapter.
Route::get('{channel}', [OmnichannelWebhookController::class, 'verify']);
Route::post('{channel}', [OmnichannelWebhookController::class, 'receive']);
