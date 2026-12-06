<?php

use App\Http\Controllers\Crm\CrmLeadController;
use Illuminate\Support\Facades\Route;

// Prospek CRM (T2C-PR2, #999). Prefix kebab-case kanonik; parameter rute memakai ULID (route key `ulid`).
Route::middleware('permission:crm_lead,true')->group(function () {
    Route::get('crm-leads', [CrmLeadController::class, 'index']);
    Route::get('crm-leads/{lead}', [CrmLeadController::class, 'show']);

    Route::post('crm-leads', [CrmLeadController::class, 'store'])
        ->middleware('permission:crm_lead.create,true');
    Route::put('crm-leads/{lead}', [CrmLeadController::class, 'update'])
        ->middleware('permission:crm_lead.edit,true');
    Route::delete('crm-leads/{lead}', [CrmLeadController::class, 'destroy'])
        ->middleware('permission:crm_lead.delete,true');

    Route::post('crm-leads/{lead}/convert', [CrmLeadController::class, 'convert'])
        ->middleware('permission:crm_lead.convert,true');
});
