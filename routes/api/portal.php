<?php

use App\Http\Controllers\Portal\CustomerPortalInvoiceController;
use App\Http\Controllers\Portal\CustomerPortalOrderController;
use App\Http\Controllers\Portal\CustomerPortalPaymentChannelController;
use App\Http\Controllers\Portal\CustomerPortalReceiptController;
use App\Http\Controllers\Portal\CustomerPortalSummaryController;
use App\Http\Controllers\Portal\CustomerPortalSupportTicketController;
use App\Http\Controllers\Portal\PortalAccountController;
use App\Http\Controllers\Portal\PortalAuthController;
use App\Http\Controllers\Portal\Vendor\VendorPortalController;
use App\Http\Controllers\Portal\Vendor\VendorPortalUploadController;
use App\Http\Middleware\EnsureExternalPortalContext;
use App\Http\Middleware\RejectRestrictedTokenOnGeneralApi;
use App\Http\Middleware\ResolveCompanyContext;
use Illuminate\Support\Facades\Route;

// Portal eksternal pelanggan/vendor (T5B-PR1, #1292). Prefix `/api/portal/v1`.
// ResolveCompanyContext dikecualikan: `PortalAccount` bukan `App\Models\User`; konteks perusahaan
// selalu dikunci dari record akun oleh EnsureExternalPortalContext (anti-IDOR lintas tenant).
Route::prefix('portal/v1')
    ->withoutMiddleware(ResolveCompanyContext::class)
    ->group(function (): void {
        // Login publik satu-satunya; dibatasi limiter `portal-auth` (bukan `throttle:api` per-user).
        Route::post('auth/login', [PortalAuthController::class, 'login'])
            ->middleware('throttle:portal-auth');

        Route::middleware([
            'auth:sanctum',
            RejectRestrictedTokenOnGeneralApi::class,
        ])->group(function (): void {
            Route::middleware(EnsureExternalPortalContext::class)->group(function (): void {
                Route::get('auth/me', [PortalAuthController::class, 'me']);
                Route::post('auth/logout', [PortalAuthController::class, 'logout']);
            });

            // Portal pelanggan (T5B-PR2, #1293). Parameter rute ULID; scope `(company_id, customer_id)`
            // selalu berasal dari akun portal di EnsureExternalPortalContext, bukan dari URL/payload.
            Route::middleware(EnsureExternalPortalContext::class . ':customer')->group(function (): void {
                Route::get('customer/summary', CustomerPortalSummaryController::class);
                Route::get('customer/payment-channels', CustomerPortalPaymentChannelController::class);

                Route::get('customer/invoices', [CustomerPortalInvoiceController::class, 'index']);
                Route::get('customer/invoices/{invoiceUlid}', [CustomerPortalInvoiceController::class, 'show']);
                Route::get('customer/invoices/{invoiceUlid}/tax-invoice', [CustomerPortalInvoiceController::class, 'taxInvoice']);
                Route::post('customer/invoices/{invoiceUlid}/pay', [CustomerPortalInvoiceController::class, 'pay']);

                Route::get('customer/orders', [CustomerPortalOrderController::class, 'index']);
                Route::get('customer/orders/{salesOrderUlid}', [CustomerPortalOrderController::class, 'show']);

                Route::get('customer/receipts', [CustomerPortalReceiptController::class, 'index']);
                Route::get('customer/receipts/{receiptUlid}', [CustomerPortalReceiptController::class, 'show']);

                Route::get('customer/support-tickets', [CustomerPortalSupportTicketController::class, 'index']);
                Route::post('customer/support-tickets', [CustomerPortalSupportTicketController::class, 'store']);
                Route::get('customer/support-tickets/{supportTicketUlid}', [CustomerPortalSupportTicketController::class, 'show']);
                Route::post('customer/support-tickets/{supportTicketUlid}/comments', [CustomerPortalSupportTicketController::class, 'storeComment']);
            });
        });

        // Portal vendor (T5B-PR4, #1295): hanya token `portal:supplier` yang lolos. Parameter
        // rute memakai ULID (Rule 10); kueri tetap dikunci `(company_id, supplier_id)` akun.
        Route::prefix('vendor')
            ->middleware([
                'auth:sanctum',
                RejectRestrictedTokenOnGeneralApi::class,
                EnsureExternalPortalContext::class . ':supplier',
            ])
            ->group(function (): void {
                Route::get('summary', [VendorPortalController::class, 'summary']);

                Route::get('purchase-orders', [VendorPortalController::class, 'purchaseOrders']);
                Route::get('purchase-orders/{purchaseOrderUlid}', [VendorPortalController::class, 'purchaseOrder']);
                Route::post('purchase-orders/{purchaseOrderUlid}/acknowledge', [VendorPortalController::class, 'acknowledgePurchaseOrder']);

                Route::get('bills', [VendorPortalController::class, 'bills']);
                Route::post('bills', [VendorPortalController::class, 'storeBill']);
                Route::get('bills/{billUlid}', [VendorPortalController::class, 'bill']);

                Route::get('payments', [VendorPortalController::class, 'payments']);
                Route::get('payments/{paymentUlid}', [VendorPortalController::class, 'payment']);

                Route::post('uploads', [VendorPortalUploadController::class, 'store']);
                Route::put('uploads/{upload}/chunks/{index}', [VendorPortalUploadController::class, 'storeChunk'])
                    ->whereNumber('index');
                Route::post('uploads/{upload}/complete', [VendorPortalUploadController::class, 'complete']);
            });
    });

// Admin back-office internal: wajib token internal (token portal/POS ditolak
// RejectRestrictedTokenOnGeneralApi), izin `portal_accounts*`, dan cakupan perusahaan aktif
// (ResolveCompanyContext + ResolvesCompanyScope di controller). Parameter rute memakai ULID (Rule 10).
Route::middleware(['auth:sanctum', RejectRestrictedTokenOnGeneralApi::class])->group(function (): void {
    Route::middleware('permission:portal_accounts,true')->group(function (): void {
        Route::get('portal-accounts', [PortalAccountController::class, 'index']);
        Route::get('portal-accounts/{portalAccount}', [PortalAccountController::class, 'show']);

        Route::post('portal-accounts', [PortalAccountController::class, 'store'])
            ->middleware('permission:portal_accounts.create,true');

        Route::put('portal-accounts/{portalAccount}', [PortalAccountController::class, 'update'])
            ->middleware('permission:portal_accounts.edit,true');

        Route::delete('portal-accounts/{portalAccount}', [PortalAccountController::class, 'destroy'])
            ->middleware('permission:portal_accounts.delete,true');
    });
});
