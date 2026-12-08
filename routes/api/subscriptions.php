<?php

use App\Http\Controllers\Subscriptions\CustomerSubscriptionController;
use App\Http\Controllers\Subscriptions\SubscriptionBillingRunController;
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

// Langganan pelanggan (T4A-PR2a, #1079): CRUD + siklus hidup. Parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:subscription,true')->group(function () {
    Route::get('subscriptions', [CustomerSubscriptionController::class, 'index']);
    Route::get('subscriptions/{subscription}', [CustomerSubscriptionController::class, 'show']);

    Route::post('subscriptions', [CustomerSubscriptionController::class, 'store'])
        ->middleware('permission:subscription.create,true');
    Route::put('subscriptions/{subscription}', [CustomerSubscriptionController::class, 'update'])
        ->middleware('permission:subscription.edit,true');
    Route::delete('subscriptions/{subscription}', [CustomerSubscriptionController::class, 'destroy'])
        ->middleware('permission:subscription.delete,true');

    Route::middleware('permission:subscription.manage_lifecycle,true')->group(function () {
        Route::post('subscriptions/{subscription}/activate', [CustomerSubscriptionController::class, 'activate']);
        Route::post('subscriptions/{subscription}/pause', [CustomerSubscriptionController::class, 'pause']);
        Route::post('subscriptions/{subscription}/resume', [CustomerSubscriptionController::class, 'resume']);
        Route::post('subscriptions/{subscription}/change-plan', [CustomerSubscriptionController::class, 'changePlan']);
        Route::post('subscriptions/{subscription}/cancel', [CustomerSubscriptionController::class, 'cancel']);
        Route::post('subscriptions/{subscription}/preview-proration', [CustomerSubscriptionController::class, 'previewProration']);
    });
});

// Penagihan langganan (T4A-PR2b, #1090): daftar, pratinjau/eksekusi batch, retry, jadwal & pengakuan pendapatan
// ditangguhkan. Baca memakai izin `subscription`; semua aksi tulis memakai `subscription.run_billing`.
Route::middleware('permission:subscription,true')->group(function () {
    Route::get('subscription-billing-records', [SubscriptionBillingRunController::class, 'indexRecords']);
    Route::get('subscription-billing-runs/summary', [SubscriptionBillingRunController::class, 'summary']);
    Route::get('subscription-revenue-schedules', [SubscriptionBillingRunController::class, 'indexSchedules']);

    Route::middleware('permission:subscription.run_billing,true')->group(function () {
        Route::post('subscription-billing-runs/preview', [SubscriptionBillingRunController::class, 'preview']);
        Route::post('subscription-billing-runs/execute', [SubscriptionBillingRunController::class, 'execute']);
        Route::post('subscription-billing-records/{billingRecord}/retry', [SubscriptionBillingRunController::class, 'retry']);
        Route::post('subscription-revenue-schedules/recognize', [SubscriptionBillingRunController::class, 'recognize']);
    });
});
