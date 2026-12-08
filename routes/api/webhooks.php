<?php

use App\Http\Controllers\WebhookEndpointController;
use Illuminate\Support\Facades\Route;

// Admin endpoint webhook keluar (T4E-PR2, #1091). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:webhook,true')->group(function () {
    Route::get('webhooks', [WebhookEndpointController::class, 'index']);

    Route::get('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'show']);

    Route::get('webhooks/{webhookEndpoint}/deliveries', [WebhookEndpointController::class, 'deliveries']);

    Route::post('webhooks', [WebhookEndpointController::class, 'store'])
        ->middleware('permission:webhook.create,true');

    Route::put('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'update'])
        ->middleware('permission:webhook.edit,true');

    Route::delete('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'destroy'])
        ->middleware('permission:webhook.delete,true');

    Route::post('webhooks/{webhookEndpoint}/rotate-secret', [WebhookEndpointController::class, 'rotateSecret'])
        ->middleware('permission:webhook.rotate,true');

    Route::post('webhooks/{webhookEndpoint}/test-ping', [WebhookEndpointController::class, 'testPing'])
        ->middleware('permission:webhook.test,true');

    Route::post('webhooks/{webhookEndpoint}/deliveries/{delivery}/replay', [WebhookEndpointController::class, 'replay'])
        ->middleware('permission:webhook.replay,true');
});
