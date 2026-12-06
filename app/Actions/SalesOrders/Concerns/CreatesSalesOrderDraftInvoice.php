<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\CustomerInvoice;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\SalesOrder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Helper pembuatan faktur draft dari SO, dipakai bersama penagihan milestone dan jasa non-stok.
 *
 * - Tahun fiskal HARUS berstatus `open` dan memuat tanggal faktur (422 bila tidak).
 * - Periode yang sudah ditutup (PeriodClosing) menolak penagihan (422 via AssertPeriodOpenForPostingAction).
 * - Nomor `INV-YYYY-NNNNNN` diambil atomik dari document_sequences (`customer_invoice`). Saat definisi
 *   baru dibuat, `last_number` dimulai dari angka maksimum INV-YYYY-* yang sudah ada agar tidak tabrakan.
 * - Jatuh tempo dari `payment_terms_days` pelanggan (default 30 bila kosong).
 */
trait CreatesSalesOrderDraftInvoice
{
    private const INVOICE_DOCUMENT_TYPE = 'customer_invoice';

    private const INVOICE_PREFIX = 'INV';

    private const INVOICE_FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const INVOICE_PADDING = 6;

    private const DEFAULT_PAYMENT_TERMS_DAYS = 30;

    /**
     * @param  array<string, mixed>  $overrides  Kolom tambahan (mis. FK milestone / sales_order_id, total, catatan).
     *
     * @throws ValidationException 422 bila tidak ada tahun fiskal terbuka untuk tanggal faktur, atau periode tertutup
     */
    protected function createSalesOrderDraftInvoice(SalesOrder $order, Carbon $invoiceDate, array $overrides, ?int $createdBy): CustomerInvoice
    {
        $fiscalYear = FiscalYear::query()
            ->open()
            ->whereDate('start_date', '<=', $invoiceDate->toDateString())
            ->whereDate('end_date', '>=', $invoiceDate->toDateString())
            ->first();

        if ($fiscalYear === null) {
            throw ValidationException::withMessages([
                'fiscal_year' => [__('sales_orders.fiscal_year_missing')],
            ]);
        }

        app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $invoiceDate->toDateString());

        $paymentDays = (int) ($order->customer->payment_terms_days ?: self::DEFAULT_PAYMENT_TERMS_DAYS);

        return CustomerInvoice::query()->create([
            'invoice_number' => $this->nextSalesOrderInvoiceNumber($order, $invoiceDate),
            'customer_id' => $order->customer_id,
            'branch_id' => $order->branch_id,
            'department_id' => $order->department_id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $invoiceDate->copy()->addDays($paymentDays)->toDateString(),
            'payment_terms' => $order->payment_terms,
            'currency' => 'IDR',
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'status' => 'draft',
            'created_by' => $createdBy,
            ...$overrides,
        ]);
    }

    /**
     * Nomor faktur atomik lewat counter `document_sequences` (kunci baris, lalu increment).
     */
    protected function nextSalesOrderInvoiceNumber(SalesOrder $order, Carbon $invoiceDate): string
    {
        $companyId = (int) ($order->company_id ?? DocumentSequence::DEFAULT_COMPANY_ID);

        $resolvedCompanyId = app(EnsureDefaultDocumentSequenceAction::class)->execute(
            documentType: self::INVOICE_DOCUMENT_TYPE,
            companyId: $companyId,
            prefix: self::INVOICE_PREFIX,
            formatPattern: self::INVOICE_FORMAT_PATTERN,
            padding: self::INVOICE_PADDING,
            resetPolicy: 'yearly',
            branchId: null,
            startingNumber: $this->highestExistingInvoiceSequence($invoiceDate),
        );

        $this->syncYearlyInvoiceCounter($resolvedCompanyId, $invoiceDate);

        return app(GenerateDocumentNumberAction::class)->execute(
            documentType: self::INVOICE_DOCUMENT_TYPE,
            branchId: null,
            date: $invoiceDate,
            companyId: $resolvedCompanyId,
        );
    }

    // Counter tahunan (period_key=YYYY) dibuat dengan last_number=0 oleh GenerateDocumentNumberAction; tanpa sinkron ini, nomor bertabrakan dengan faktur yang sudah ada (409 permanen).
    private function syncYearlyInvoiceCounter(int $companyId, Carbon $invoiceDate): void
    {
        $highestExisting = $this->highestExistingInvoiceSequence($invoiceDate);

        DocumentSequence::query()->firstOrCreate(
            [
                'company_id' => $companyId,
                'branch_id' => null,
                'document_type' => self::INVOICE_DOCUMENT_TYPE,
                'period_key' => $invoiceDate->format('Y'),
            ],
            [
                'prefix' => self::INVOICE_PREFIX,
                'format_pattern' => self::INVOICE_FORMAT_PATTERN,
                'reset_policy' => 'yearly',
                'padding' => self::INVOICE_PADDING,
                'last_number' => $highestExisting,
                'is_active' => true,
            ],
        );

        DocumentSequence::query()
            ->where('company_id', $companyId)
            ->whereNull('branch_id')
            ->where('document_type', self::INVOICE_DOCUMENT_TYPE)
            ->where('period_key', $invoiceDate->format('Y'))
            ->where('last_number', '<', $highestExisting)
            ->update(['last_number' => $highestExisting]);
    }

    /**
     * Angka urut tertinggi `INV-YYYY-*` yang sudah ada pada tahun faktur (0 bila belum ada).
     */
    private function highestExistingInvoiceSequence(Carbon $invoiceDate): int
    {
        $yearPrefix = self::INVOICE_PREFIX . '-' . $invoiceDate->format('Y') . '-';

        return (int) (CustomerInvoice::query()
            ->where('invoice_number', 'like', $yearPrefix . '%')
            ->pluck('invoice_number')
            ->map(fn ($value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0);
    }
}
