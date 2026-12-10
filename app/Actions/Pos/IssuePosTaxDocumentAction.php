<?php

namespace App\Actions\Pos;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\FiscalYear;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penerbitan dokumen pajak POS native (T6C-POS-PR10, #1262; blueprint §5.4 Masalah 3).
 *
 * - `digunggung`: TIDAK membuat `TaxInvoice` individual; hanya menyinkronkan `TaxDocumentLine`
 *   per item (`taxable_type = PosOrder::class`) dengan snapshot DPP 8 desimal.
 * - `standard_tax_invoice` (B2B di toko): validasi identitas pajak lalu terbitkan Faktur Pajak
 *   keluaran melalui `CreateTaxInvoiceAction`. Bila masa pajak `transacted_at` sudah ditutup
 *   `PeriodClosing` dan deferral diizinkan, pesanan ditandai `pending_closed_period_review`
 *   (HTTP sukses, omzet kasir tidak hilang) untuk ditindaklanjuti Admin Pajak.
 * - `PosRefund` atas pesanan B2B: terbitkan `TaxInvoice::KIND_NOTA_RETUR` dan tautkan
 *   `pos_refunds.nota_retur_tax_invoice_id`.
 *
 * Seluruh nominal memakai string desimal/BCMath; tidak ada cast float.
 */
class IssuePosTaxDocumentAction
{
    private const IDENTITY_PATTERN_16 = '/\A\d{16}\z/';

    private const IDENTITY_PATTERN_22 = '/\A\d{22}\z/';

    /**
     * Status pesanan yang belum final: dokumen pajak tidak boleh diterbitkan sebelum lunas
     * (`open_bill`) atau ketika pesanan sudah batal/void.
     *
     * @var list<string>
     */
    private const NON_FINAL_STATUSES = [
        PosOrder::STATUS_OPEN_BILL,
        PosOrder::STATUS_CANCELLED,
        PosOrder::STATUS_VOIDED,
    ];

    public function __construct(
        private readonly CreateTaxInvoiceAction $createTaxInvoice,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(PosOrder|PosRefund $document, bool $allowClosedPeriodDeferral = true): PosOrder|PosRefund
    {
        return $document instanceof PosRefund
            ? $this->issueNotaRetur($document, $allowClosedPeriodDeferral)
            : $this->issueOrder($document, $allowClosedPeriodDeferral);
    }

    private function issueOrder(PosOrder $order, bool $allowClosedPeriodDeferral): PosOrder
    {
        return DB::transaction(function () use ($order, $allowClosedPeriodDeferral): PosOrder {
            $locked = PosOrder::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($locked->tax_invoice_id !== null || $locked->coretax_export_batch_id !== null) {
                return $locked;
            }

            if (in_array($locked->status, self::NON_FINAL_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => __('tax_invoices.pos_order_status_not_issuable', ['status' => $locked->status]),
                ]);
            }

            $this->syncTaxLines($locked);

            if ($locked->tax_treatment === PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE) {
                return $this->issueB2bInvoice($locked, $allowClosedPeriodDeferral);
            }

            $locked->forceFill([
                'tax_status' => $this->hasCompletedDigunggungBatch($locked)
                    ? PosOrder::TAX_STATUS_AMENDMENT_DRAFT
                    : PosOrder::TAX_STATUS_READY,
            ])->save();

            return $locked->refresh();
        });
    }

    private function issueB2bInvoice(PosOrder $order, bool $allowClosedPeriodDeferral): PosOrder
    {
        $this->assertB2bIdentity($order);

        if ($this->isTaxPeriodClosed($order)) {
            if (! $allowClosedPeriodDeferral) {
                throw ValidationException::withMessages([
                    'tax_date' => __('period_closings.posting_locked', ['date' => $order->transacted_at->toDateString()]),
                ]);
            }

            $order->forceFill([
                'tax_status' => PosOrder::TAX_STATUS_PENDING_CLOSED_PERIOD_REVIEW,
                'tax_invoice_id' => null,
            ])->save();

            return $order->refresh();
        }

        $taxInvoice = $this->createTaxInvoice->execute([
            'source_type' => PosOrder::class,
            'source_id' => $order->getKey(),
            'tax_invoice_number' => $this->numbers->execute(
                'faktur_pajak',
                '010',
                (int) $order->branch_id,
                $order->transacted_at,
                (int) $order->company_id,
            ),
            'tax_date' => $order->transacted_at->toDateString(),
            'tax_period_year' => (int) $order->tax_period_year,
            'tax_period_month' => (int) $order->tax_period_month,
            'created_by' => (int) $order->cashier_user_id,
        ]);

        $order->forceFill([
            'tax_invoice_id' => $taxInvoice->getKey(),
            'tax_status' => PosOrder::TAX_STATUS_READY,
        ])->save();

        return $order->refresh();
    }

    private function issueNotaRetur(PosRefund $refund, bool $allowClosedPeriodDeferral): PosRefund
    {
        return DB::transaction(function () use ($refund, $allowClosedPeriodDeferral): PosRefund {
            $locked = PosRefund::query()->lockForUpdate()->findOrFail($refund->getKey());

            if ($locked->nota_retur_tax_invoice_id !== null) {
                return $locked;
            }

            $order = PosOrder::query()->findOrFail($locked->pos_order_id);

            if ($order->tax_treatment !== PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE) {
                // Retur digunggung diselesaikan lewat pengurangan agregasi Coretax, bukan nota retur.
                return $locked;
            }

            if ($order->tax_invoice_id === null) {
                throw ValidationException::withMessages([
                    'pos_order_id' => __('tax_invoices.nota_retur_requires_issued'),
                ]);
            }

            $refundedAt = Carbon::parse($locked->refunded_at);

            // Retur offline yang masuk setelah masa pajaknya ditutup: tanpa deferral eksplisit
            // tetap ditolak; dengan deferral dibiarkan tanpa nota retur agar sinkronisasi kasir
            // tidak gagal 422 dan dapat ditindaklanjuti Admin Pajak.
            if ($this->isDatePeriodClosed($refundedAt, (int) $locked->company_id, (int) $locked->branch_id)) {
                if (! $allowClosedPeriodDeferral) {
                    throw ValidationException::withMessages([
                        'tax_date' => __('period_closings.posting_locked', ['date' => $refundedAt->toDateString()]),
                    ]);
                }

                return $locked;
            }

            $taxInvoice = $this->createTaxInvoice->execute([
                'source_type' => PosRefund::class,
                'source_id' => $locked->getKey(),
                'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
                'replaced_tax_invoice_id' => $order->tax_invoice_id,
                'tax_invoice_number' => $this->numbers->execute(
                    'nota_retur',
                    'NR',
                    (int) $locked->branch_id,
                    $refundedAt,
                    (int) $locked->company_id,
                ),
                'tax_date' => $refundedAt->toDateString(),
                'tax_period_year' => (int) $locked->tax_period_year,
                'tax_period_month' => (int) $locked->tax_period_month,
                'created_by' => (int) $locked->created_by,
            ]);

            $locked->forceFill(['nota_retur_tax_invoice_id' => $taxInvoice->getKey()])->save();

            return $locked->refresh();
        });
    }

    /**
     * Sinkronkan rincian pajak per item pesanan secara idempoten (delete + insert dalam transaksi).
     */
    private function syncTaxLines(PosOrder $order): void
    {
        TaxDocumentLine::query()
            ->where('taxable_type', $order->getMorphClass())
            ->where('taxable_id', $order->getKey())
            ->delete();

        $items = PosOrderItem::query()
            ->with('taxRule')
            ->where('pos_order_id', $order->getKey())
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            $rule = $item->taxRule;

            if ($rule === null || $item->tax_rule_id === null) {
                continue;
            }

            TaxDocumentLine::query()->create([
                'branch_id' => $order->branch_id,
                'company_id' => $order->company_id,
                'taxable_type' => $order->getMorphClass(),
                'taxable_id' => $order->getKey(),
                'taxable_item_type' => $item->getMorphClass(),
                'taxable_item_id' => $item->getKey(),
                'tax_rule_id' => $rule->getKey(),
                'account_id' => $rule->account_id,
                'tax_type' => $rule->tax_type,
                'is_withholding' => false,
                'is_creditable' => true,
                'base_amount' => (string) $item->line_total,
                'dpp_multiplier_snapshot' => (string) ($item->dpp_multiplier_snapshot ?? $rule->dpp_multiplier),
                'dpp_amount' => (string) $item->dpp_amount,
                'rate_percent_snapshot' => (string) $rule->rate_percent,
                'tax_amount' => (string) $item->tax_amount,
                'transaction_currency' => (string) $order->currency,
                'tax_exchange_rate' => '1.000000',
                'dpp_idr' => (string) $item->dpp_amount,
                'tax_amount_idr' => (string) $item->tax_amount,
            ]);
        }
    }

    /**
     * Identitas pajak pembeli B2B wajib: NPWP-16 atau NIK-16, ditambah NITKU-22.
     */
    private function assertB2bIdentity(PosOrder $order): void
    {
        $npwp = trim((string) ($order->counterparty_npwp_16 ?? ''));
        $nik = trim((string) ($order->counterparty_nik ?? ''));
        $nitku = trim((string) ($order->counterparty_nitku_22 ?? ''));

        if (preg_match(self::IDENTITY_PATTERN_16, $npwp) !== 1 && preg_match(self::IDENTITY_PATTERN_16, $nik) !== 1) {
            throw ValidationException::withMessages([
                'counterparty_npwp_16' => __('tax_invoices.identity_digits', ['length' => 16]),
            ]);
        }

        if (preg_match(self::IDENTITY_PATTERN_22, $nitku) !== 1) {
            throw ValidationException::withMessages([
                'counterparty_nitku_22' => __('tax_invoices.identity_digits', ['length' => 22]),
            ]);
        }

        // Normalisasi agar snapshot faktur tidak menyimpan string kosong untuk kolom nullable.
        $order->forceFill([
            'counterparty_npwp_16' => $npwp !== '' ? $npwp : null,
            'counterparty_nik' => $nik !== '' ? $nik : null,
            'counterparty_nitku_22' => $nitku,
        ])->save();
    }

    /**
     * Masa pajak `transacted_at` sudah ditutup FiscalYear/PeriodClosing (sync offline terlambat).
     */
    private function isTaxPeriodClosed(PosOrder $order): bool
    {
        return $this->isDatePeriodClosed($order->transacted_at->copy(), (int) $order->company_id, (int) $order->branch_id);
    }

    /**
     * Tanggal transaksi/retur berada pada FiscalYear yang tutup atau periode yang dikunci.
     */
    private function isDatePeriodClosed(Carbon $date, int $companyId, int $branchId): bool
    {
        $fiscalYear = FiscalYear::query()
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->first();

        if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
            return true;
        }

        return app(AssertPeriodOpenForPostingAction::class)->isLocked(
            (int) $fiscalYear->getKey(),
            $date,
            $companyId,
            $branchId,
        );
    }

    /**
     * Pesanan offline yang terlambat masuk ke masa pajak yang sudah punya batch final menjadi
     * draf pembetulan SPT Masa Digunggung, bukan dianggap siap ekspor pertama kali.
     */
    private function hasCompletedDigunggungBatch(PosOrder $order): bool
    {
        return CoretaxExportBatch::query()
            ->where('company_id', $order->company_id)
            ->where('branch_id', $order->branch_id)
            ->where('tax_period_year', $order->tax_period_year)
            ->where('tax_period_month', $order->tax_period_month)
            ->whereIn('export_type', CoretaxExportTemplate::DIGUNGGUNG_TYPES)
            ->where('status', CoretaxExportBatch::STATUS_COMPLETED)
            ->exists();
    }
}
