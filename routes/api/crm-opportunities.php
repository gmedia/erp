<?php

use App\Http\Controllers\Crm\CrmOpportunityController;
use Illuminate\Support\Facades\Route;

// Peluang CRM (T2C-PR3, #1009). Prefix kebab-case kanonik; parameter rute memakai ULID (route key `ulid`).
// `summary` WAJIB didaftarkan sebelum `{opportunity}` agar tidak tertangkap sebagai ULID.
Route::middleware('permission:crm_opportunity,true')->group(function () {
    Route::get('crm-opportunities', [CrmOpportunityController::class, 'index']);
    Route::get('crm-opportunities/summary', [CrmOpportunityController::class, 'summary']);
    Route::get('crm-opportunities/{opportunity}', [CrmOpportunityController::class, 'show']);

    Route::post('crm-opportunities', [CrmOpportunityController::class, 'store'])
        ->middleware('permission:crm_opportunity.create,true');
    Route::put('crm-opportunities/{opportunity}', [CrmOpportunityController::class, 'update'])
        ->middleware('permission:crm_opportunity.edit,true');
    Route::delete('crm-opportunities/{opportunity}', [CrmOpportunityController::class, 'destroy'])
        ->middleware('permission:crm_opportunity.delete,true');

    Route::post('crm-opportunities/{opportunity}/transition', [CrmOpportunityController::class, 'transition'])
        ->middleware('permission:crm_opportunity.edit,true');
    Route::post('crm-opportunities/{opportunity}/convert-to-quotation', [CrmOpportunityController::class, 'convertToQuotation'])
        ->middleware(['permission:crm_opportunity.convert,true', 'permission:sales_quotation.create,true']);
});
