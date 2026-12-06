<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\CustomerInvoice;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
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

    private const QUANTITY_SCALE = 2;

    private const MONEY_SCALE = 2;

    private const RATIO_SCALE = 8;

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

        // Definisi default dibuat tanpa startingNumber: sinkron di bawah yang menaikkan counter
        // ke nomor tertinggi yang sudah ada. Dengan begitu customer_invoices hanya dipindai sekali.
        $resolvedCompanyId = app(EnsureDefaultDocumentSequenceAction::class)->execute(
            documentType: self::INVOICE_DOCUMENT_TYPE,
            companyId: $companyId,
            prefix: self::INVOICE_PREFIX,
            formatPattern: self::INVOICE_FORMAT_PATTERN,
            padding: self::INVOICE_PADDING,
            resetPolicy: 'yearly',
            branchId: null,
        );

        $this->syncYearlyInvoiceCounter($resolvedCompanyId, $invoiceDate);

        return app(GenerateDocumentNumberAction::class)->execute(
            documentType: self::INVOICE_DOCUMENT_TYPE,
            branchId: null,
            date: $invoiceDate,
            companyId: $resolvedCompanyId,
        );
    }

    /**
     * Subtotal (DPP) dan pajak untuk kuantitas yang ditagih. Penagihan terakhir (billed + remaining == quantity)
     * memakai sisa-eksak dari nilai tersimpan, tanpa akumulasi pembulatan. Dipakai jalur jasa & stok.
     *
     * @return array{0: string, 1: string} [subtotal, tax]
     */
    protected function billedLineAmounts(SalesOrderItem $item, string $remaining): array
    {
        // Seluruh qty sekali tagih (belum pernah ditagih): nilai tersimpan langsung, tanpa proporsi.
        $fullLine = bccomp((string) $item->quantity, $remaining, self::QUANTITY_SCALE) === 0
            && bccomp((string) $item->billed_quantity, '0', self::QUANTITY_SCALE) === 0;

        if ($fullLine) {
            $tax = (string) $item->tax_amount;

            return [bcsub((string) $item->line_total, $tax, self::MONEY_SCALE), $tax];
        }

        $isLastBilling = bccomp(
            bcadd((string) $item->billed_quantity, $remaining, self::QUANTITY_SCALE),
            (string) $item->quantity,
            self::QUANTITY_SCALE,
        ) === 0;

        if ($isLastBilling) {
            $billedLineTotal = $this->proportion((string) $item->line_total, (string) $item->billed_quantity, (string) $item->quantity);
            $billedTax = $this->proportion((string) $item->tax_amount, (string) $item->billed_quantity, (string) $item->quantity);
            $lineTotal = bcsub((string) $item->line_total, $billedLineTotal, self::MONEY_SCALE);
            $tax = bcsub((string) $item->tax_amount, $billedTax, self::MONEY_SCALE);

            return [bcsub($lineTotal, $tax, self::MONEY_SCALE), $tax];
        }

        $lineTotal = $this->proportion((string) $item->line_total, $remaining, (string) $item->quantity);
        $tax = $this->proportion((string) $item->tax_amount, $remaining, (string) $item->quantity);

        return [bcsub($lineTotal, $tax, self::MONEY_SCALE), $tax];
    }

    /**
     * nilai * bagian / total, dibulatkan ke 2 desimal (bcmath).
     */
    protected function proportion(string $value, string $part, string $whole): string
    {
        if (bccomp($whole, '0', self::QUANTITY_SCALE) <= 0) {
            return '0.00';
        }

        return bcdiv(bcmul($value, $part, self::RATIO_SCALE), $whole, self::MONEY_SCALE);
    }

    /**
     * Akun pendapatan baris SO. Tanpa akun, penagihan ditolak agar jurnal AR tidak memakai akun tebakan.
     *
     * @throws ValidationException 422
     */
    protected function revenueAccountId(SalesOrderItem $item): int
    {
        if ($item->account_id === null) {
            throw ValidationException::withMessages([
                'items' => [__('sales_orders.revenue_account_required')],
            ]);
        }

        return (int) $item->account_id;
    }

    private function syncYearlyInvoiceCounter(?int $companyId, Carbon $invoiceDate): void
    {
        app(SyncYearlyDocumentCounterAction::class)->execute(
            companyId: $companyId,
            documentType: self::INVOICE_DOCUMENT_TYPE,
            prefix: self::INVOICE_PREFIX,
            formatPattern: self::INVOICE_FORMAT_PATTERN,
            padding: self::INVOICE_PADDING,
            date: $invoiceDate,
            modelClass: CustomerInvoice::class,
            numberColumn: 'invoice_number',
        );
    }
}
