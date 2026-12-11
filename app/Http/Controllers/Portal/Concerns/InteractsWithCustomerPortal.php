<?php

namespace App\Http\Controllers\Portal\Concerns;

use App\Exceptions\ApiErrorException;
use App\Http\Middleware\EnsureExternalPortalContext;
use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\PortalAccount;
use App\Models\SalesOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Konteks bersama endpoint `/api/portal/v1/customer/*` (T5B-PR2, #1293).
 *
 * Perusahaan dan pelanggan HANYA berasal dari atribut yang ditulis `EnsureExternalPortalContext`
 * (record `PortalAccount`), bukan dari input klien. Setiap kueri wajib memakai
 * `(company_id, customer_id)` tersebut; ULID hanyalah kunci URL, bukan kontrol akses.
 *
 * Seluruh nominal dihitung dengan BCMath. PHP 8.4 melempar `ValueError` untuk string kosong pada
 * `bc*()`, sehingga semua nilai dibersihkan lewat `decimal()` sebelum masuk operasi BCMath.
 */
trait InteractsWithCustomerPortal
{
    /**
     * Status faktur yang boleh dilihat pelanggan (draf internal dan dokumen batal tidak pernah tampil).
     *
     * @var list<string>
     */
    protected const VISIBLE_INVOICE_STATUSES = ['sent', 'partially_paid', 'paid', 'overdue'];

    /**
     * Status faktur yang masih memiliki eksposur piutang.
     *
     * @var list<string>
     */
    protected const OPEN_INVOICE_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /**
     * Status penerimaan piutang yang sudah final (draf/batal bukan riwayat pembayaran pelanggan).
     *
     * @var list<string>
     */
    protected const VISIBLE_RECEIPT_STATUSES = ['confirmed', 'reconciled'];

    protected function portalAccount(Request $request): PortalAccount
    {
        $account = $request->attributes->get(EnsureExternalPortalContext::ATTRIBUTE);

        if (! $account instanceof PortalAccount || ! $account->isCustomer()) {
            throw ApiErrorException::translated(403, 'portal.external_account_required', 'portal.external_account_required');
        }

        return $account;
    }

    protected function portalCompanyId(Request $request): int
    {
        return (int) $this->portalAccount($request)->company_id;
    }

    protected function portalCustomerId(Request $request): int
    {
        $partyId = $request->attributes->get(EnsureExternalPortalContext::PARTY_ATTRIBUTE);

        if (! is_numeric($partyId)) {
            throw ApiErrorException::translated(403, 'portal.external_account_required', 'portal.external_account_required');
        }

        return (int) $partyId;
    }

    /**
     * Faktur milik pelanggan portal, diresolusi ketat lewat ULID (fallback id numerik tidak dipakai).
     */
    protected function resolvePortalInvoice(Request $request, string $invoiceUlid): CustomerInvoice
    {
        $invoice = CustomerInvoice::query()
            ->where('company_id', $this->portalCompanyId($request))
            ->where('customer_id', $this->portalCustomerId($request))
            ->where('ulid', $this->normalizeUlid($invoiceUlid))
            ->whereIn('status', self::VISIBLE_INVOICE_STATUSES)
            ->first();

        if ($invoice === null) {
            throw $this->portalNotFound();
        }

        return $invoice;
    }

    /**
     * Pesanan penjualan milik pelanggan portal. Draf/pending approval adalah dokumen internal.
     */
    protected function resolvePortalSalesOrder(Request $request, string $salesOrderUlid): SalesOrder
    {
        $order = SalesOrder::query()
            ->where('company_id', $this->portalCompanyId($request))
            ->where('customer_id', $this->portalCustomerId($request))
            ->where('ulid', $this->normalizeUlid($salesOrderUlid))
            ->whereNotIn('status', [SalesOrder::STATUS_DRAFT, SalesOrder::STATUS_PENDING_APPROVAL])
            ->first();

        if ($order === null) {
            throw $this->portalNotFound();
        }

        return $order;
    }

    protected function resolvePortalReceipt(Request $request, string $receiptUlid): ArReceipt
    {
        $receipt = ArReceipt::query()
            ->where('company_id', $this->portalCompanyId($request))
            ->where('customer_id', $this->portalCustomerId($request))
            ->where('ulid', $this->normalizeUlid($receiptUlid))
            ->whereIn('status', self::VISIBLE_RECEIPT_STATUSES)
            ->first();

        if ($receipt === null) {
            throw $this->portalNotFound();
        }

        return $receipt;
    }

    protected function perPage(Request $request): int
    {
        $value = $request->query('per_page');

        return max(1, min(100, is_numeric($value) ? (int) $value : 15));
    }

    /**
     * String desimal aman untuk BCMath: menolak null/string kosong/non-numerik menjadi '0'.
     */
    protected function decimal(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }

        $string = trim((string) ($value ?? ''));

        return preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $string) === 1 ? $string : '0';
    }

    /**
     * Normalisasi nominal uang ke skala 2 dengan BCMath.
     */
    protected function money(mixed $value): string
    {
        return bcadd($this->decimal($value), '0', 2);
    }

    /**
     * Sisa tagihan = grand_total - amount_received - credit_note_amount - withholding_tax_amount
     * (BCMath, minimum nol). Faktur yang tidak lagi menagih (draf/batal/void/lunas) selalu nol.
     */
    protected function outstandingBalance(CustomerInvoice $invoice): string
    {
        if (in_array($invoice->status, ['draft', 'cancelled', 'void', 'paid'], true)) {
            return '0.00';
        }

        $balance = bcsub(
            bcsub(
                bcsub($this->decimal($invoice->grand_total), $this->decimal($invoice->amount_received), 2),
                $this->decimal($invoice->credit_note_amount),
                2,
            ),
            $this->decimal($invoice->withholding_tax_amount),
            2,
        );

        return bccomp($balance, '0.00', 2) > 0 ? $balance : '0.00';
    }

    protected function portalNotFound(): ApiErrorException
    {
        return ApiErrorException::translated(404, 'portal.resource_not_found', 'portal.resource_not_found');
    }

    /**
     * ULID wajib 26 karakter; id numerik legacy sengaja ditolak agar URL portal tidak pernah
     * memakai PK (Rule 10).
     */
    private function normalizeUlid(string $ulid): string
    {
        $value = strtolower(trim($ulid));

        if (! Str::isUlid($value)) {
            throw $this->portalNotFound();
        }

        return $value;
    }
}
