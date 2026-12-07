<?php

use App\Http\Controllers\Subscriptions\SubscriptionPlanController;
use Illuminate\Support\Facades\Route;

// Paket langganan (T4A-PR1, #1075). Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:subscription_plan,true')->group(function () {
    Route::get('subscription-plans', [SubscriptionPlanController::class, 'index']);
    Route::get('subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'show']);
    Route::get('subscription-plans/{subscriptionPlan}/preview-price', [SubscriptionPlanController::class, 'previewPrice']);

    Route::post('subscription-plans', [SubscriptionPlanController::class, 'store'])
        ->middleware('permission:subscription_plan.create,true');
    Route::put('subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'update'])
        ->middleware('permission:subscription_plan.edit,true');
    Route::delete('subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'destroy'])
        ->middleware('permission:subscription_plan.delete,true');
});
