<?php

use App\Http\Controllers\Assistant\AssistantAdminController;
use App\Http\Controllers\Assistant\AssistantConversationController;
use App\Http\Controllers\Assistant\AssistantFeedbackController;
use App\Http\Controllers\Assistant\AssistantGuideController;
use App\Http\Controllers\Assistant\AssistantStatusController;
use App\Http\Controllers\Assistant\AssistantTurnController;
use Illuminate\Support\Facades\Route;

// Asisten AI (F0b-2b, rancangan v4 §6.5). Hanya pemilik percakapan yang dapat
// membaca isi; `assistant.admin` hanya mendapat metadata lewat admin/usage.
Route::middleware('permission:assistant.use,true')->group(function () {
    Route::get('assistant/status', AssistantStatusController::class);
    Route::get('assistant/guides/search', AssistantGuideController::class);

    Route::get('assistant/conversations', [AssistantConversationController::class, 'index']);
    Route::post('assistant/conversations', [AssistantConversationController::class, 'store']);
    Route::get('assistant/conversations/{conversation}', [AssistantConversationController::class, 'show'])
        ->whereUlid('conversation');
    Route::delete('assistant/conversations/{conversation}', [AssistantConversationController::class, 'destroy'])
        ->whereUlid('conversation');

    Route::post('assistant/conversations/{conversation}/messages', [AssistantTurnController::class, 'store'])
        ->whereUlid('conversation')
        ->middleware('throttle:assistant');

    Route::get('assistant/messages/{message}/stream', [AssistantTurnController::class, 'stream'])
        ->whereUlid('message')
        ->withoutMiddleware('throttle:api')
        ->middleware('throttle:assistant-stream');
    Route::post('assistant/messages/{message}/cancel', [AssistantTurnController::class, 'cancel'])
        ->whereUlid('message');
    Route::post('assistant/messages/{message}/feedback', [AssistantFeedbackController::class, 'store'])
        ->whereUlid('message');
});

Route::middleware('permission:assistant.admin,true')->group(function () {
    Route::get('assistant/admin/usage', AssistantAdminController::class);
});
