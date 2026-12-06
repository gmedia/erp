<?php

use App\Http\Controllers\Tax\TaxInvoiceController;
use App\Http\Controllers\Tax\WithholdingTaxSlipController;
use Illuminate\Support\Facades\Route;

// Faktur Pajak, Faktur Pengganti & Nota Retur (T1A-PR4). Route key ULID ({tax_invoice}).
Route::middleware('permission:tax_report,true')->group(function () {
    Route::get('tax-invoices', [TaxInvoiceController::class, 'index']);
    Route::get('tax-invoices/{tax_invoice}', [TaxInvoiceController::class, 'show']);

    Route::post('tax-invoices', [TaxInvoiceController::class, 'store'])
        ->middleware('permission:tax_report.create,true');
    Route::put('tax-invoices/{tax_invoice}', [TaxInvoiceController::class, 'update'])
        ->middleware('permission:tax_report.edit,true');
    Route::post('tax-invoices/{tax_invoice}/ready', [TaxInvoiceController::class, 'ready'])
        ->middleware('permission:tax_report.edit,true');
    Route::post('tax-invoices/{tax_invoice}/replace', [TaxInvoiceController::class, 'replace'])
        ->middleware('permission:tax_report.create,true');
    Route::post('tax-invoices/{tax_invoice}/nota-retur', [TaxInvoiceController::class, 'notaRetur'])
        ->middleware('permission:tax_report.create,true');
    Route::post('tax-invoices/{tax_invoice}/cancel', [TaxInvoiceController::class, 'cancel'])
        ->middleware('permission:tax_report.edit,true');
    Route::delete('tax-invoices/{tax_invoice}', [TaxInvoiceController::class, 'destroy'])
        ->middleware('permission:tax_report.delete,true');

    // Bukti Potong PPh (T1A-PR5). Route key ULID ({withholding_tax_slip}), tanpa berkas rute terpisah.
    Route::get('withholding-tax-slips', [WithholdingTaxSlipController::class, 'index']);
    Route::get('withholding-tax-slips/{withholding_tax_slip}', [WithholdingTaxSlipController::class, 'show']);

    Route::post('withholding-tax-slips', [WithholdingTaxSlipController::class, 'store'])
        ->middleware('permission:tax_report.create,true');
    Route::put('withholding-tax-slips/{withholding_tax_slip}', [WithholdingTaxSlipController::class, 'update'])
        ->middleware('permission:tax_report.edit,true');
    Route::post('withholding-tax-slips/{withholding_tax_slip}/issue', [WithholdingTaxSlipController::class, 'issue'])
        ->middleware('permission:tax_report.edit,true');
    Route::post('withholding-tax-slips/{withholding_tax_slip}/void', [WithholdingTaxSlipController::class, 'void'])
        ->middleware('permission:tax_report.edit,true');
    Route::delete('withholding-tax-slips/{withholding_tax_slip}', [WithholdingTaxSlipController::class, 'destroy'])
        ->middleware('permission:tax_report.delete,true');
});
