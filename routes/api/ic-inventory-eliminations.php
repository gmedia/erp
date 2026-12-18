<?php

use App\Http\Controllers\IcInventoryEliminations\IcInventoryEliminationController;
use Illuminate\Support\Facades\Route;

// Buku lot persediaan antar perusahaan & pratinjau eliminasi laba belum terealisasi (T9A-PR4, #1681).
// URL publik memakai ULID; rute statis `preview` didaftarkan sebelum parameter.
Route::middleware(['auth:sanctum', 'permission:ic_inventory_elimination,true'])->group(function () {
    Route::get('ic-inventory-eliminations', [IcInventoryEliminationController::class, 'index']);
    Route::get('ic-inventory-eliminations/preview', [IcInventoryEliminationController::class, 'preview']);
    Route::get('ic-inventory-eliminations/{icInventoryLotLedger}', [IcInventoryEliminationController::class, 'show']);

    Route::post('ic-inventory-eliminations', [IcInventoryEliminationController::class, 'store'])
        ->middleware('permission:ic_inventory_elimination.create,true');
    Route::put('ic-inventory-eliminations/{icInventoryLotLedger}', [IcInventoryEliminationController::class, 'update'])
        ->middleware('permission:ic_inventory_elimination.edit,true');
    Route::delete('ic-inventory-eliminations/{icInventoryLotLedger}', [IcInventoryEliminationController::class, 'destroy'])
        ->middleware('permission:ic_inventory_elimination.delete,true');
});
