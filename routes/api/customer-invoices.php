<?php

use App\Http\Controllers\CustomerInvoiceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'permission:customer_invoice'])->group(function () {
    Route::get('customer-invoices', [CustomerInvoiceController::class, 'index']);
    Route::get('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'show']);
    Route::get('customer-invoices/{customer_invoice}/pdf', [CustomerInvoiceController::class, 'pdf']);
    Route::get('customer-invoices/{customer_invoice}/reminders', [CustomerInvoiceController::class, 'reminders']);
    Route::post('customer-invoices/export', [CustomerInvoiceController::class, 'export']);

    Route::post('customer-invoices', [CustomerInvoiceController::class, 'store'])
        ->middleware('permission:customer_invoice.create,true');
    Route::put('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'update'])
        ->middleware('permission:customer_invoice.edit,true');
    Route::delete('customer-invoices/{customer_invoice}', [CustomerInvoiceController::class, 'destroy'])
        ->middleware('permission:customer_invoice.delete,true');
    Route::post('customer-invoices/{customer_invoice}/send-email', [CustomerInvoiceController::class, 'sendEmail'])
        ->middleware(['permission:customer_invoice.edit,true', 'throttle:10,1,document-email']);

    // Lampiran boleh diubah pada status apa pun, termasuk sent/paid: nilai dan jurnal tidak tersentuh (#2075).
    Route::get('customer-invoices/{customer_invoice}/attachment', [CustomerInvoiceController::class, 'downloadAttachment']);
    Route::post('customer-invoices/{customer_invoice}/attachment', [CustomerInvoiceController::class, 'storeAttachment'])
        ->middleware('permission:customer_invoice.edit,true');
    Route::delete('customer-invoices/{customer_invoice}/attachment', [CustomerInvoiceController::class, 'destroyAttachment'])
        ->middleware('permission:customer_invoice.edit,true');
});
