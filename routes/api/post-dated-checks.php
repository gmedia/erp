<?php

use App\Http\Controllers\PostDatedCheckController;
use Illuminate\Support\Facades\Route;

// Giro Mundur / Post-Dated Check (T7B1-PR4, #1585). URL publik memakai ULID (`{postDatedCheck}`).
Route::middleware(['auth:sanctum', 'permission:post_dated_check,true'])->group(function () {
    Route::get('post-dated-checks', [PostDatedCheckController::class, 'index']);
    Route::get('post-dated-checks/{postDatedCheck}', [PostDatedCheckController::class, 'show']);

    Route::post('post-dated-checks', [PostDatedCheckController::class, 'store'])
        ->middleware('permission:post_dated_check.create,true');
    Route::post('post-dated-checks/{postDatedCheck}/deposit', [PostDatedCheckController::class, 'deposit'])
        ->middleware('permission:post_dated_check.edit,true');
    Route::post('post-dated-checks/{postDatedCheck}/clear', [PostDatedCheckController::class, 'clear'])
        ->middleware('permission:post_dated_check.edit,true');
    Route::post('post-dated-checks/{postDatedCheck}/bounce', [PostDatedCheckController::class, 'bounce'])
        ->middleware('permission:post_dated_check.edit,true');
});
