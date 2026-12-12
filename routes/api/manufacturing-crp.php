<?php

use App\Http\Controllers\Manufacturing\CapacityRequirementsPlanningController;
use Illuminate\Support\Facades\Route;

// Capacity Requirements Planning (Track 6B, T6B-PR2, #1333). Beban routing vs kapasitas kalender.
Route::get('manufacturing/crp', [CapacityRequirementsPlanningController::class, 'index'])
    ->middleware('permission:manufacturing_crp_report');
