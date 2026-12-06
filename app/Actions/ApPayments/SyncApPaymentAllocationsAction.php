<?php

namespace App\Actions\ApPayments;

use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SyncsWithholdingAllocations;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\SupplierBill;
use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SyncApPaymentAllocationsAction
{
    use RecreatesItems;
    use SyncsWithholdingAllocations;

    /** Payment statuses whose allocations reduce bill balances (has journal). */
    public const POSTED_STATUSES = ['confirmed', 'reconciled'];

    public function execute(ApPayment $apPayment, array $allocations): void
    {
        DB::transaction(function () use ($apPayment, $allocations): void {
            $previousBillIds = $apPayment->allocations()->pluck('supplier_bill_id');
            $previousSlipIds = $apPayment->allocations()->pluck('withholding_tax_slip_id')->all();

            $this->assertWithholdingRows(
                $allocations,
                (int) $apPayment->branch_id,
                WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
                'supplier_bill_id',
                'supplier_bill_id',
            );

            if (in_array($apPayment->status, self::POSTED_STATUSES, true)) {
                $this->assertWithinOutstanding($apPayment, $allocations);
                $this->assertSlipCapacity($allocations, $this->postedOtherSlipQuery($apPayment));
            }

            $normalized = $this->recreateItems(
                $apPayment->allocations(),
                $allocations,
                fn (array $allocation): array => [
                    'supplier_bill_id' => (int) $allocation['supplier_bill_id'],
                    'allocated_amount' => (float) $allocation['allocated_amount'],
                    'discount_taken' => (float) ($allocation['discount_taken'] ?? 0),
                    'withholding_amount' => $this->normalizeWithholdingAmount($allocation),
                    'withholding_tax_slip_id' => $this->normalizeWithholdingSlipId($allocation),
                    'notes' => $allocation['notes'] ?? null,
                ],
            );

            $this->syncSlipStatuses(
                [...$previousSlipIds, ...collect($normalized)->pluck('withholding_tax_slip_id')->all()],
                in_array($apPayment->status, self::POSTED_STATUSES, true) ? (int) $apPayment->id : null,
                'ap_payment_id',
                $this->postedSlipQuery(),
            );

            $totalAllocated = collect($normalized)->sum(static fn (array $row) => (float) $row['allocated_amount']);
            $totalAmount = (float) $apPayment->total_amount;

            $apPayment->update([
                'total_allocated' => (string) $totalAllocated,
                'total_unallocated' => (string) ($totalAmount - $totalAllocated),
            ]);

            // Sync bills touched now or before (e.g. allocation removed/cancelled)
            $affectedBillIds = collect($normalized)->pluck('supplier_bill_id')
                ->merge($previousBillIds)
                ->unique();
            $this->refreshBills($affectedBillIds);
        });
    }

    /**
     * Recalculate amount_paid/amount_due from POSTED payments only.
     * Draft, pending, cancelled and void payments never reduce a bill's balance.
     *
     * @param  iterable<int, int|string>  $billIds
     */
    public function refreshBills(iterable $billIds): void
    {
        foreach (collect($billIds)->unique() as $billId) {
            $bill = SupplierBill::where('id', $billId)->lockForUpdate()->first();
            if ($bill === null) {
                continue;
            }

            // Issue #437: diskon alokasi ikut mengurangi sisa bill (settlement = kas + diskon).
            $totalPaid = ApPaymentAllocation::query()
                ->where('supplier_bill_id', $billId)
                ->whereHas('payment', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(allocated_amount + discount_taken), 0) as settled')
                ->value('settled');

            // T1A-PR5: kredit potong PPh posted ikut mengurangi sisa tagihan.
            $withholdingTotal = ApPaymentAllocation::query()
                ->where('supplier_bill_id', $billId)
                ->whereHas('payment', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(withholding_amount), 0) as withheld')
                ->value('withheld');

            $bill->update([
                'amount_paid' => (string) $totalPaid,
                'withholding_tax_amount' => (string) $withholdingTotal,
                'amount_due' => (string) ((float) $bill->grand_total - $totalPaid - (float) $withholdingTotal),
            ]);
            $bill->updatePaymentStatus();
        }
    }

    /**
     * Confirm without an allocations payload: re-check the stored allocations so an
     * overflowing draft cannot be confirmed by a status-only PUT.
     */
    public function assertStoredWithinOutstanding(ApPayment $apPayment): void
    {
        $stored = $apPayment->allocations()
            ->get(['supplier_bill_id', 'allocated_amount', 'discount_taken'])
            ->toArray();

        $this->assertWithinOutstanding($apPayment, $stored);
    }

    /**
     * Re-check overflow at confirm time, under a row lock, against POSTED payments
     * only (other drafts do not bind the quota).
     *
     * @param  array<int, array<string, mixed>>  $allocations
     */
    private function assertWithinOutstanding(ApPayment $apPayment, array $allocations): void
    {
        // Issue #437: setiap alokasi memakan kas + diskon dari sisa bill.
        // T1A-PR5: kredit potong PPh ikut memakan sisa tagihan.
        $requested = collect($allocations)
            ->groupBy(fn (array $row) => (int) $row['supplier_bill_id'])
            ->map(fn ($rows) => $rows->sum(fn (array $row) => (float) $row['allocated_amount']
                + (float) ($row['discount_taken'] ?? 0)
                + (float) ($row['withholding_amount'] ?? 0)));

        foreach ($requested as $billId => $amount) {
            $bill = SupplierBill::where('id', $billId)->lockForUpdate()->first();
            if ($bill === null) {
                continue;
            }

            $postedOthers = ApPaymentAllocation::query()
                ->where('supplier_bill_id', $billId)
                ->where('ap_payment_id', '!=', $apPayment->id)
                ->whereHas('payment', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES))
                ->selectRaw('COALESCE(SUM(allocated_amount + discount_taken + withholding_amount), 0) as settled')
                ->value('settled');

            $max = (float) $bill->grand_total - (float) $postedOthers;

            if ($amount > $max + 0.00001) {
                throw ValidationException::withMessages([
                    'allocations' => ["Allocation exceeds bill outstanding amount. Maximum: {$max}"],
                ]);
            }
        }
    }

    /**
     * Alokasi kredit potong posted lintas seluruh payment posted.
     *
     * @return Builder<ApPaymentAllocation>
     */
    private function postedSlipQuery(): Builder
    {
        return ApPaymentAllocation::query()
            ->whereHas('payment', fn ($q) => $q->whereIn('status', self::POSTED_STATUSES));
    }

    /**
     * Alokasi kredit potong posted milik payment lain (tidak termasuk payment ini).
     *
     * @return Builder<ApPaymentAllocation>
     */
    private function postedOtherSlipQuery(ApPayment $apPayment): Builder
    {
        return $this->postedSlipQuery()
            ->where('ap_payment_id', '!=', $apPayment->id);
    }
}
