<?php

namespace App\Actions\ArReceipts;

use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Concerns\SyncsWithholdingAllocations;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\CustomerInvoice;
use App\Models\PostDatedCheckAllocation;
use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SyncArReceiptAllocationsAction
{
    use RecreatesItems;
    use SnapshotsDocumentFx;
    use SyncsWithholdingAllocations;

    /** Receipt statuses whose allocations reduce invoice balances (has journal). */
    public const POSTED_STATUSES = ['confirmed', 'reconciled'];

    public function execute(ArReceipt $arReceipt, array $allocations): void
    {
        DB::transaction(function () use ($arReceipt, $allocations) {
            $previousInvoiceIds = $arReceipt->allocations()->pluck('customer_invoice_id');
            $previousSlipIds = $arReceipt->allocations()->pluck('withholding_tax_slip_id')->all();

            $this->assertWithholdingRows(
                $allocations,
                (int) $arReceipt->branch_id,
                WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                'customer_invoice_id',
                'customer_invoice_id',
            );

            if (in_array($arReceipt->status, self::POSTED_STATUSES, true)) {
                $this->assertWithinOutstanding($arReceipt, $allocations);
                $this->assertSlipCapacity($allocations, $this->postedOtherSlipQuery($arReceipt));
            }

            $normalized = $this->recreateItems(
                $arReceipt->allocations(),
                $allocations,
                fn (array $allocation): array => [
                    'customer_invoice_id' => (int) $allocation['customer_invoice_id'],
                    'allocated_amount' => (float) $allocation['allocated_amount'],
                    'discount_given' => (float) ($allocation['discount_given'] ?? 0),
                    'withholding_amount' => $this->normalizeWithholdingAmount($allocation),
                    'withholding_tax_slip_id' => $this->normalizeWithholdingSlipId($allocation),
                    'notes' => $allocation['notes'] ?? null,
                ]
            );

            $this->syncSlipStatuses(
                [...$previousSlipIds, ...collect($normalized)->pluck('withholding_tax_slip_id')->all()],
                'ar_receipt_id',
                $this->postedSlipQuery(),
            );

            $totalAllocated = collect($normalized)->sum(static fn (array $row) => (float) $row['allocated_amount']);
            $totalAmount = (float) $arReceipt->total_amount;
            $totalUnallocated = $totalAmount - $totalAllocated;

            // T2A-PR4 (#1020): kurs di-snapshot selama belum dijurnal (status confirmed tanpa jurnal ikut).
            $fxSnapshot = $this->shouldSnapshotReceiptFx($arReceipt)
                ? $this->fxPaymentSnapshot($arReceipt, (float) $arReceipt->total_amount, 'receipt_date')
                : [];

            $arReceipt->update([
                'total_allocated' => (string) $totalAllocated,
                'total_unallocated' => (string) $totalUnallocated,
                ...$fxSnapshot,
            ]);

            // Sync invoices touched now or before (e.g. allocation removed/cancelled)
            $affectedInvoiceIds = collect($normalized)->pluck('customer_invoice_id')
                ->merge($previousInvoiceIds)
                ->unique();
            $this->refreshInvoices($affectedInvoiceIds);
        });
    }

    /**
     * Recalculate amount_received/amount_due from POSTED receipts plus active AR post-dated checks.
     * Draft, cancelled and void receipts (and bounced/cancelled checks) never reduce an invoice's balance.
     * Invoice rows are locked in ascending id order for consistent lock ordering across callers.
     *
     * @param  iterable<int, int|string>  $invoiceIds
     */
    public function refreshInvoices(iterable $invoiceIds): void
    {
        $sortedIds = collect($invoiceIds)
            ->map(fn (int|string $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values();

        foreach ($sortedIds as $invoiceId) {
            $invoice = CustomerInvoice::where('id', $invoiceId)->lockForUpdate()->first();
            if (! $invoice) {
                continue;
            }

            // Issue #437: diskon alokasi ikut mengurangi sisa invoice (settlement = kas + diskon).
            $receiptReceived = ArReceiptAllocation::query()
                ->where('customer_invoice_id', $invoiceId)
                ->whereHas('receipt', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(allocated_amount + discount_given), 0) as settled')
                ->value('settled');
            $checkReceived = PostDatedCheckAllocation::query()
                ->contributingAr()
                ->where('customer_invoice_id', $invoiceId)
                ->sum('allocated_amount');
            $totalReceived = bcadd((string) $receiptReceived, (string) $checkReceived, 2);
            // T1A-PR5: kredit potong PPh posted ikut mengurangi sisa tagihan.
            $withholdingTotal = ArReceiptAllocation::query()
                ->where('customer_invoice_id', $invoiceId)
                ->whereHas('receipt', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(withholding_amount), 0) as withheld')
                ->value('withheld');
            $invoice->updateBalance([
                'amount_received' => $totalReceived,
                'withholding_tax_amount' => (string) $withholdingTotal,
            ]);
        }
    }

    /**
     * Confirm draft tanpa payload allocations (status-only PUT): validasi ulang alokasi tersimpan
     * (termasuk kredit potong & slip) terhadap kuota posted, lalu tandai slip sebagai allocated.
     */
    public function confirmStoredAllocations(ArReceipt $arReceipt): void
    {
        DB::transaction(function () use ($arReceipt) {
            $stored = $arReceipt->allocations()
                ->get(['customer_invoice_id', 'allocated_amount', 'discount_given', 'withholding_amount', 'withholding_tax_slip_id'])
                ->map(fn ($row) => $row->toArray())
                ->all();

            $this->assertWithholdingRows(
                $stored,
                (int) $arReceipt->branch_id,
                WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                'customer_invoice_id',
                'customer_invoice_id',
            );
            $this->assertWithinOutstanding($arReceipt, $stored);
            $this->assertSlipCapacity($stored, $this->postedOtherSlipQuery($arReceipt));

            $this->syncSlipStatuses(
                collect($stored)->pluck('withholding_tax_slip_id')->all(),
                'ar_receipt_id',
                $this->postedSlipQuery(),
            );

            // B3: confirm status-only harus tetap men-snapshot kurs valas bila belum pernah di-snapshot.
            if ($arReceipt->base_amount === null && $this->shouldSnapshotReceiptFx($arReceipt)) {
                $arReceipt->update($this->fxPaymentSnapshot($arReceipt, (float) $arReceipt->total_amount, 'receipt_date'));
            }

            $this->refreshInvoices(collect($stored)->pluck('customer_invoice_id'));
        });
    }

    /**
     * Posted cancel/void: lepas semua kredit potong (slip kembali issued), lalu refresh invoice.
     */
    public function releaseAllocations(ArReceipt $arReceipt): void
    {
        DB::transaction(function () use ($arReceipt) {
            $allocations = $arReceipt->allocations()->get(['customer_invoice_id', 'withholding_tax_slip_id']);
            $slipIds = $allocations->pluck('withholding_tax_slip_id')->all();
            $invoiceIds = $allocations->pluck('customer_invoice_id')->all();

            // T2A-PR4 (#1020): jurnal dibatalkan/void -> nilai base & selisih kurs alokasi direset.
            $arReceipt->allocations()->update([
                'settled_base_amount' => null,
                'realized_fx_gain_loss' => 0,
            ]);
            $arReceipt->allocations()->delete();

            $this->syncSlipStatuses($slipIds, 'ar_receipt_id', $this->postedSlipQuery());
            $this->refreshInvoices($invoiceIds);
        });
    }

    /**
     * Draft PUT tanpa allocations: hitung ulang kurs & base_amount bila mata uang/kurs/tanggal/total berubah (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshDocumentFx(ArReceipt $arReceipt, array $changes, bool $currencyChanged): void
    {
        $this->refreshPaymentFxOnUpdate(
            $arReceipt,
            $changes,
            ['total_amount', 'exchange_rate', 'receipt_date'],
            'receipt_date',
            $currencyChanged,
            $this->shouldSnapshotReceiptFx($arReceipt),
        );
    }

    /**
     * Snapshot kurs receipt selama belum dijurnal dan tidak dibatalkan/void (B3).
     */
    private function shouldSnapshotReceiptFx(ArReceipt $arReceipt): bool
    {
        return $arReceipt->journal_entry_id === null
            && ! in_array($arReceipt->status, ['cancelled', 'void'], true);
    }

    /**
     * Re-check overflow at confirm time, under a row lock, against POSTED receipts
     * only (other drafts do not bind the quota). Prevents two drafts that each fit
     * the outstanding amount from both being confirmed.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     */
    private function assertWithinOutstanding(ArReceipt $arReceipt, array $allocations): void
    {
        // Issue #437: setiap alokasi memakan kas + diskon dari sisa invoice.
        // T1A-PR5: kredit potong PPh ikut memakan sisa tagihan.
        $requested = collect($allocations)
            ->groupBy(fn (array $row) => (int) $row['customer_invoice_id'])
            ->map(fn ($rows) => $rows->sum(fn (array $row) => (float) $row['allocated_amount']
                + (float) ($row['discount_given'] ?? 0)
                + (float) ($row['withholding_amount'] ?? 0)))
            ->sortKeys();

        foreach ($requested as $invoiceId => $amount) {
            $invoice = CustomerInvoice::where('id', $invoiceId)->lockForUpdate()->first();
            if (! $invoice) {
                continue;
            }

            $postedOthers = ArReceiptAllocation::query()
                ->where('customer_invoice_id', $invoiceId)
                ->where('ar_receipt_id', '!=', $arReceipt->id)
                ->whereHas('receipt', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(allocated_amount + discount_given + withholding_amount), 0) as settled')
                ->value('settled');
            $checkAllocated = PostDatedCheckAllocation::query()
                ->contributingAr()
                ->where('customer_invoice_id', $invoiceId)
                ->sum('allocated_amount');

            $max = (float) bcsub(
                bcsub($invoice->balanceBeforeReceipts(), (string) $postedOthers, 2),
                (string) $checkAllocated,
                2,
            );

            if ($amount > $max + 0.00001) {
                throw ValidationException::withMessages([
                    'allocations' => ["Allocation exceeds invoice outstanding amount. Maximum: {$max}"],
                ]);
            }
        }
    }

    /**
     * Alokasi kredit potong posted untuk slip (semua receipt posted).
     *
     * @return Builder<ArReceiptAllocation>
     */
    private function postedSlipQuery(): Builder
    {
        return ArReceiptAllocation::query()
            ->whereHas('receipt', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES));
    }

    /**
     * Alokasi kredit potong posted milik receipt lain (tidak termasuk receipt ini).
     *
     * @return Builder<ArReceiptAllocation>
     */
    private function postedOtherSlipQuery(ArReceipt $arReceipt): Builder
    {
        return $this->postedSlipQuery()
            ->where('ar_receipt_id', '!=', $arReceipt->id);
    }
}
