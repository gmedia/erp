<?php

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('permission:user,true')->group(function () {
    Route::get('users', [UserController::class, 'apiIndex']);
    Route::get('users/table', [UserController::class, 'apiTable']);
    Route::get('users/{user}', [UserController::class, 'apiShow']);
});

// The limiter also caps guesses at the administrator's own password.
Route::post('users/{user}/two-factor/reset', [UserController::class, 'resetTwoFactor'])
    ->middleware(['permission:user.reset_two_factor,true', 'throttle:10,1'])
    // Same answer as for a user outside the company scope, so the two can't be told apart.
    ->missing(fn () => throw ApiErrorException::translated(404, 'two_factor.user_not_found', 'two_factor.user_not_found'));
