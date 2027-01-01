<?php

use App\Http\Controllers\SupportTicketController;
use Illuminate\Support\Facades\Route;

// Customer support tickets (#2291). Public route parameter uses ULID only.
Route::middleware('permission:support_ticket,true')->prefix('support-tickets')->group(function () {
    Route::get('/', [SupportTicketController::class, 'index']);
    Route::get('{supportTicket}', [SupportTicketController::class, 'show']);

    Route::post('/', [SupportTicketController::class, 'store'])
        ->middleware('permission:support_ticket.create,true');

    Route::middleware('permission:support_ticket.manage,true')->group(function () {
        Route::put('{supportTicket}', [SupportTicketController::class, 'update']);
        Route::delete('{supportTicket}', [SupportTicketController::class, 'destroy']);
        Route::post('{supportTicket}/transition', [SupportTicketController::class, 'transition']);
        Route::post('{supportTicket}/comments', [SupportTicketController::class, 'storeComment']);
    });
});
