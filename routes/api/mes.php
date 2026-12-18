<?php

use App\Http\Controllers\Mes\MesController;
use Illuminate\Support\Facades\Route;

// Shop-Floor Tablet MES (T9B-PR7, #1684). Parameter rute sesi memakai ULID (route key `ulid`).
Route::middleware('permission:mes,true')->group(function () {
    Route::get('mes', [MesController::class, 'index'])
        ->name('mes.index');

    Route::get('mes/sessions/{mesWorkSession}', [MesController::class, 'sessions'])
        ->name('mes.sessions.show');

    Route::post('mes/events', [MesController::class, 'recordEvent'])
        ->middleware('permission:mes.operate,true')
        ->name('mes.events.store');

    Route::post('mes/orders/{productionOrder}/complete', [MesController::class, 'completeOrder'])
        ->middleware('permission:mes.complete,true')
        ->name('mes.orders.complete');
});
