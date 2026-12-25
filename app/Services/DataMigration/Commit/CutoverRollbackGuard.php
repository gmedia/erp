<?php

namespace App\Services\DataMigration\Commit;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\CutoverRejectedException;
use App\Models\Asset;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\LandedCostLine;
use App\Models\MigrationBatch;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\WithholdingTaxSlip;

/**
 * Tier 1 rollback cutover (T7A-PR4, #1600): pra-pemeriksaan tanpa efek samping.
 *
 * Rollback ditolak 422 bila (a) periode/tahun fiskal salah satu jurnal cutover kini tertutup
 * (`data_migration.rollback_period_closed`), atau (b) dokumen/stok/aset hasil cutover sudah punya aktivitas
 * hilir — pelunasan, nota kredit, pembayaran, retur, pemotongan pajak, mutasi stok keluar yang membuat saldo
 * negatif, penyusutan, mutasi aset — (`data_migration.rollback_downstream_activity`). Tidak ada jurnal yang
 * dibalik sebelum seluruh batch dalam grup lolos pemeriksaan ini.
 */
final class CutoverRollbackGuard
{
    private const MAX_REPORTED = 50;

    public function __construct(private readonly AssertPeriodOpenForPostingAction $period) {}

    /**
     * @param  list<MigrationBatch>  $batches
     */
    public function assertRollbackable(array $batches): void
    {
        $closed = [];
        $dirty = [];

        foreach ($batches as $batch) {
            $records = CutoverBatchRecords::forBatch($batch);

            $closed = [...$closed, ...$this->closedPeriods($batch, $records)];
            $dirty = [
                ...$dirty,
                ...$this->dirtyInvoices($batch, $records),
                ...$this->dirtyBills($batch, $records),
                ...$this->dirtyStock($batch, $records),
                ...$this->dirtyAssets($batch, $records),
            ];
        }

        if ($closed !== []) {
            throw new CutoverRejectedException(
                'data_migration.rollback_period_closed',
                __('data_migration.rollback_period_closed'),
                ['closed_periods' => array_slice($closed, 0, self::MAX_REPORTED), 'total' => count($closed)],
            );
        }

        if ($dirty !== []) {
            throw new CutoverRejectedException(
                'data_migration.rollback_downstream_activity',
                __('data_migration.rollback_downstream_activity', ['count' => count($dirty)]),
                ['blocking_records' => array_slice($dirty, 0, self::MAX_REPORTED), 'total' => count($dirty)],
            );
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function closedPeriods(MigrationBatch $batch, CutoverBatchRecords $records): array
    {
        $ids = $records->createdIds(JournalEntry::class);
        $found = [];

        foreach (JournalEntry::query()->with('fiscalYear')->whereIn('id', $ids)->get() as $journal) {
            $reason = null;

            if (! $journal->fiscalYear->isOpen()) {
                $reason = 'fiscal_year_closed';
            } elseif ($this->period->isLocked(
                (int) $journal->fiscal_year_id,
                $journal->entry_date,
                $journal->company_id !== null ? (int) $journal->company_id : null,
                $journal->branch_id !== null ? (int) $journal->branch_id : null,
            )) {
                $reason = 'period_locked';
            }

            if ($reason !== null) {
                $found[] = [
                    'batch_ulid' => (string) $batch->ulid,
                    'journal_entry_id' => (int) $journal->id,
                    'entry_number' => (string) $journal->entry_number,
                    'entry_date' => $journal->entry_date->toDateString(),
                    'reason' => $reason,
                ];
            }
        }

        return $found;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dirtyInvoices(MigrationBatch $batch, CutoverBatchRecords $records): array
    {
        $dirty = [];

        $invoices = CustomerInvoice::query()->whereIn('id', $records->createdIds(CustomerInvoice::class))->get();

        foreach ($invoices as $invoice) {
            $reasons = [];

            if (! in_array($invoice->status, ['sent', 'overdue'], true)) {
                $reasons[] = 'status_changed';
            }

            foreach (['amount_received', 'credit_note_amount', 'withholding_tax_amount', 'down_payment_applied'] as $column) {
                if (bccomp((string) $invoice->getAttribute($column), '0', 2) > 0) {
                    $reasons[] = $column;
                }
            }

            $checks = [
                'ar_receipt_allocation' => $invoice->receiptAllocations()->exists(),
                'credit_note' => $invoice->creditNotes()->exists(),
                'sales_return' => SalesReturn::query()->where('customer_invoice_id', $invoice->id)->exists(),
                'withholding_tax_slip' => WithholdingTaxSlip::query()
                    ->where('customer_invoice_id', $invoice->id)
                    ->exists(),
            ];

            $reasons = [...$reasons, ...array_keys(array_filter($checks))];

            if ($reasons !== []) {
                $dirty[] = $this->problem(
                    $batch,
                    'customer_invoice',
                    (int) $invoice->id,
                    (string) $invoice->invoice_number,
                    $reasons,
                );
            }
        }

        return $dirty;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dirtyBills(MigrationBatch $batch, CutoverBatchRecords $records): array
    {
        $dirty = [];

        foreach (SupplierBill::query()->whereIn('id', $records->createdIds(SupplierBill::class))->get() as $bill) {
            $reasons = [];

            if (! in_array($bill->status, ['confirmed', 'overdue'], true)) {
                $reasons[] = 'status_changed';
            }

            foreach (['amount_paid', 'withholding_tax_amount'] as $column) {
                if (bccomp((string) $bill->getAttribute($column), '0', 2) > 0) {
                    $reasons[] = $column;
                }
            }

            $checks = [
                'ap_payment_allocation' => $bill->paymentAllocations()->exists(),
                'landed_cost' => LandedCostLine::query()->where('supplier_bill_id', $bill->id)->exists(),
                'withholding_tax_slip' => WithholdingTaxSlip::query()->where('supplier_bill_id', $bill->id)->exists(),
            ];

            $reasons = [...$reasons, ...array_keys(array_filter($checks))];

            if ($reasons !== []) {
                $dirty[] = $this->problem(
                    $batch,
                    'supplier_bill',
                    (int) $bill->id,
                    (string) $bill->bill_number,
                    $reasons,
                );
            }
        }

        return $dirty;
    }

    /**
     * Saldo awal persediaan tidak boleh sudah terpakai: setelah movement cutover ditarik, saldo berjalan produk +
     * gudang (dan bin) tidak boleh menjadi negatif, lot harus masih tersedia, serial harus masih `in_stock`.
     *
     * @return list<array<string, mixed>>
     */
    private function dirtyStock(MigrationBatch $batch, CutoverBatchRecords $records): array
    {
        $movementIds = $records->createdIds(StockMovement::class);

        if ($movementIds === []) {
            return [];
        }

        $dirty = [];
        $movements = StockMovement::query()->with('lotAllocations')->whereIn('id', $movementIds)->get();

        $groups = $movements->groupBy(
            static fn (StockMovement $movement): string => $movement->product_id . ':' . $movement->warehouse_id,
        );

        foreach ($groups as $group) {
            /** @var StockMovement $first */
            $first = $group->first();

            if ($this->runsNegative((int) $first->product_id, (int) $first->warehouse_id, null, $movementIds)) {
                $dirty[] = $this->problem(
                    $batch,
                    'stock_movement',
                    (int) $first->id,
                    (string) $first->reference_number,
                    ['stock_would_go_negative'],
                );
            }

            foreach ($group->pluck('warehouse_bin_id')->filter()->unique() as $binId) {
                if ($this->runsNegative(
                    (int) $first->product_id,
                    (int) $first->warehouse_id,
                    (int) $binId,
                    $movementIds,
                )) {
                    $dirty[] = $this->problem(
                        $batch,
                        'stock_movement',
                        (int) $first->id,
                        (string) $first->reference_number,
                        ['bin_stock_would_go_negative'],
                    );
                }
            }
        }

        $lotNeeds = [];

        foreach ($movements as $movement) {
            foreach ($movement->lotAllocations as $allocation) {
                if ($allocation->product_serial_id !== null) {
                    $serial = ProductSerial::query()->find($allocation->product_serial_id);

                    if (
                        $serial === null
                        || $serial->status !== ProductSerial::STATUS_IN_STOCK
                        || (int) $serial->warehouse_id !== (int) $movement->warehouse_id
                    ) {
                        $dirty[] = $this->problem(
                            $batch,
                            'product_serial',
                            (int) $allocation->product_serial_id,
                            $serial === null ? '' : (string) $serial->serial_number,
                            ['serial_not_in_stock'],
                        );
                    }

                    continue;
                }

                if ($allocation->product_lot_id !== null) {
                    $lotNeeds[(int) $allocation->product_lot_id] = bcadd(
                        $lotNeeds[(int) $allocation->product_lot_id] ?? '0.00',
                        (string) $allocation->quantity,
                        2,
                    );
                }
            }
        }

        foreach ($lotNeeds as $lotId => $needed) {
            $lot = ProductLot::query()->find($lotId);

            if ($lot === null || bccomp($lot->availableQuantity(), $needed, 2) < 0) {
                $dirty[] = $this->problem(
                    $batch,
                    'product_lot',
                    $lotId,
                    $lot === null ? '' : (string) $lot->lot_number,
                    ['lot_stock_consumed'],
                );
            }
        }

        return $dirty;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dirtyAssets(MigrationBatch $batch, CutoverBatchRecords $records): array
    {
        $dirty = [];

        foreach (Asset::query()->whereIn('id', $records->createdIds(Asset::class))->get() as $asset) {
            $checks = [
                'depreciation_posted' => $asset->depreciationLines()->exists(),
                'asset_movement' => $asset->movements()->exists(),
                'asset_maintenance' => $asset->maintenances()->exists(),
                'asset_stocktake' => $asset->stocktakeItems()->exists(),
            ];
            $reasons = array_keys(array_filter($checks));

            if ($reasons !== []) {
                $dirty[] = $this->problem($batch, 'asset', (int) $asset->id, (string) $asset->asset_code, $reasons);
            }
        }

        return $dirty;
    }

    /**
     * Saldo berjalan (urut waktu) tanpa movement cutover: apakah pernah negatif?
     *
     * @param  list<int>  $excludeIds
     */
    private function runsNegative(int $productId, int $warehouseId, ?int $binId, array $excludeIds): bool
    {
        $balance = '0.00';

        $movements = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->when($binId !== null, static fn ($query) => $query->where('warehouse_bin_id', $binId))
            ->whereNotIn('id', $excludeIds)
            ->orderBy('moved_at')
            ->orderBy('id')
            ->get(['quantity_in', 'quantity_out']);

        foreach ($movements as $movement) {
            $balance = bcsub(bcadd($balance, (string) $movement->quantity_in, 2), (string) $movement->quantity_out, 2);

            if (bccomp($balance, '0.00', 2) < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $reasons
     * @return array<string, mixed>
     */
    private function problem(MigrationBatch $batch, string $type, int $id, string $number, array $reasons): array
    {
        return [
            'batch_ulid' => (string) $batch->ulid,
            'record_type' => $type,
            'record_id' => $id,
            'number' => $number,
            'reasons' => array_values(array_unique($reasons)),
        ];
    }
}
