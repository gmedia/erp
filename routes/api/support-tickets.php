<?php

use App\Http\Controllers\SupportTicketAssignmentRuleController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\SupportTicketEscalationController;
use Illuminate\Support\Facades\Route;

// Customer support tickets (#2291), routing rules and SLA escalations (#2361).
// Public route parameters use ULID only.
Route::middleware('permission:support_ticket,true')->prefix('support-tickets')->group(function () {
    Route::middleware('permission:support_ticket.manage_routing,true')->prefix('assignment-rules')->group(function () {
        Route::get('/', [SupportTicketAssignmentRuleController::class, 'index']);
        Route::post('/', [SupportTicketAssignmentRuleController::class, 'store']);
        Route::get('{assignmentRule}', [SupportTicketAssignmentRuleController::class, 'show']);
        Route::put('{assignmentRule}', [SupportTicketAssignmentRuleController::class, 'update']);
        Route::delete('{assignmentRule}', [SupportTicketAssignmentRuleController::class, 'destroy']);
    });

    Route::get('escalations', [SupportTicketEscalationController::class, 'index'])
        ->middleware('permission:support_ticket.view_escalations,true');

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
