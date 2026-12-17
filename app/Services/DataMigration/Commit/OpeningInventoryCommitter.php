<?php

namespace App\Services\DataMigration\Commit;

use App\Models\DocumentLotAllocation;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\StockPostingService;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Persediaan awal (`opening_inventory`) — T7A-PR4, #1600.
 *
 * Per baris: movement masuk `adjustment_in` bertanggal cutover lewat {@see StockPostingService} (lot/serial
 * dialokasikan lewat alokasi dokumen `migration_staging_rows`, saldo bin ikut `warehouse_bin_id` movement),
 * lalu satu jurnal `opening` per cabang: `Dr Persediaan 11300 / Cr 39900` sebesar kuantitas x biaya satuan.
 */
final class OpeningInventoryCommitter extends AbstractCutoverCommitter
{
    public const LOT_DOCUMENT_TYPE = 'migration_staging_rows';

    public function __construct(
        OpeningJournalPoster $journals,
        CutoverBatchRecorder $recorder,
        CutoverPartnerProvisioner $partners,
        CutoverAccountResolver $accounts,
        private readonly StockPostingService $stock,
    ) {
        parent::__construct($journals, $recorder, $partners, $accounts);
    }

    public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
    {
        $inventory = (int) $context->role(CutoverAccountResolver::ROLE_INVENTORY)->id;
        $clearing = (int) $context->clearing()->id;

        /** @var array<int, list<array{account_id: int, debit: string, credit: string, memo: string}>> $linesByBranch */
        $linesByBranch = [];

        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);
            $branchId = (int) $this->branchFor($payload, $context, $row)->id;
            $productCode = $this->requiredString($payload, 'product_code', $row);
            $product = $this->productFor($productCode, $context, $row);
            $warehouse = $this->warehouseFor($payload, $context, $branchId, $row);
            $binId = $this->binIdFor($payload, $warehouse, $row);
            $quantity = $this->decimalField($payload, 'quantity', $row, positive: true);
            $unitCost = $this->decimalField($payload, 'unit_cost', $row, positive: false);
            $totalCost = $this->money(bcmul($quantity, $unitCost, 6));

            $trackedBefore = $this->allocateTracking($row, $payload, $product, $warehouse, $quantity);

            $movement = $this->stock->postOpeningBalance(
                product: $product,
                warehouseId: (int) $warehouse->id,
                warehouseBinId: $binId,
                quantity: $quantity,
                unitCost: $unitCost,
                movedAt: Carbon::parse($context->cutoverDate),
                referenceType: $batch->getMorphClass(),
                referenceId: (int) $batch->id,
                referenceNumber: OpeningJournalPoster::batchReference($batch),
                sourceLineId: (int) $row->id,
                lotDocumentType: self::LOT_DOCUMENT_TYPE,
                createdBy: $context->userId,
                notes: __('data_migration.commit.stock_movement_note'),
            );

            $this->recordStock($batch, $context, $movement, $row, $productCode, $trackedBefore, $totalCost, $branchId);

            if (bccomp($totalCost, '0.00', 2) > 0) {
                $memo = __('data_migration.dry_run.inventory_line_memo', ['product' => $productCode]);
                $linesByBranch[$branchId][] = [
                    'account_id' => $inventory,
                    'debit' => $totalCost,
                    'credit' => '0.00',
                    'memo' => $memo,
                ];
                $linesByBranch[$branchId][] = [
                    'account_id' => $clearing,
                    'debit' => '0.00',
                    'credit' => $totalCost,
                    'memo' => $memo,
                ];
            }
        }

        ksort($linesByBranch, SORT_NUMERIC);

        foreach ($linesByBranch as $branchId => $lines) {
            $this->journals->post(
                $batch,
                $context,
                (int) $branchId,
                OpeningJournalPoster::batchReference($batch),
                __('data_migration.commit.journal_description', [
                    'type' => MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
                ]),
                $lines,
                recordMetadata: ['entity_type' => MigrationPresetRegistry::ENTITY_OPENING_INVENTORY],
            );
        }

        $this->markCommitted($rows);
    }

    private function productFor(string $code, CutoverCommitContext $context, MigrationStagingRow $row): Product
    {
        $product = Product::query()->visibleToCompany($context->companyId)->where('code', $code)->first();

        if ($product === null) {
            throw $this->invalidRow($row, 'dry_run.invalid_product_reference', ['code' => $code]);
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function warehouseFor(
        array $payload,
        CutoverCommitContext $context,
        int $branchId,
        MigrationStagingRow $row,
    ): Warehouse {
        $code = $this->requiredString($payload, 'warehouse_code', $row);
        $query = Warehouse::query()->where('code', $code)->orderBy('id');
        CompanyQueryScope::apply($query, $context->companyId);
        $candidates = $query->get();

        $warehouse = $candidates
            ->first(static fn (Warehouse $candidate): bool => (int) $candidate->branch_id === $branchId)
            ?? $candidates->first();

        if ($warehouse === null) {
            throw $this->invalidRow($row, 'dry_run.invalid_warehouse_reference', ['code' => $code]);
        }

        return $warehouse;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function binIdFor(array $payload, Warehouse $warehouse, MigrationStagingRow $row): ?int
    {
        $code = $this->stringValue($payload['bin_code'] ?? null);

        if ($code === null) {
            return null;
        }

        $bin = WarehouseBin::query()->where('warehouse_id', $warehouse->id)->where('code', $code)->first();

        if ($bin === null) {
            throw $this->invalidRow($row, 'dry_run.invalid_bin_reference', ['code' => $code]);
        }

        return (int) $bin->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function decimalField(array $payload, string $field, MigrationStagingRow $row, bool $positive): string
    {
        $value = $this->parseDecimal($payload[$field] ?? null);

        if ($value === null || ($positive ? bccomp($value, '0', 2) <= 0 : bccomp($value, '0', 2) < 0)) {
            throw $this->invalidRow($row, $positive ? 'dry_run.invalid_quantity' : 'dry_run.invalid_unit_cost');
        }

        return $value;
    }

    /**
     * Alokasi dokumen lot/serial untuk produk ber-tracking. Mengembalikan keberadaan lot/serial sebelum posting
     * agar pencatatan batch dapat membedakan `created` dari `updated`.
     *
     * @param  array<string, mixed>  $payload
     * @return array{lot_existed: bool, serial_existed: bool}
     */
    private function allocateTracking(
        MigrationStagingRow $row,
        array $payload,
        Product $product,
        Warehouse $warehouse,
        string $quantity,
    ): array {
        $state = ['lot_existed' => false, 'serial_existed' => false];

        if (! $product->requiresTracking()) {
            return $state;
        }

        $lotNumber = $this->stringValue($payload['lot_number'] ?? null);
        $serialNumber = $this->stringValue($payload['serial_number'] ?? null);

        if (
            ($product->usesSerialTracking() && $serialNumber === null)
            || ($product->usesLotTracking() && $lotNumber === null)
        ) {
            throw $this->invalidRow($row, 'commit.tracking_data_required', ['code' => (string) $product->code]);
        }

        $lot = $lotNumber === null ? null : ProductLot::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->where('lot_number', $lotNumber)
            ->first();
        $state['lot_existed'] = $lot !== null;

        if ($serialNumber !== null) {
            $state['serial_existed'] = ProductSerial::query()
                ->where('product_id', $product->id)
                ->where('serial_number', $serialNumber)
                ->exists();
        }

        DocumentLotAllocation::query()->create([
            'document_item_type' => self::LOT_DOCUMENT_TYPE,
            'document_item_id' => $row->id,
            'product_lot_id' => $lot?->id,
            'lot_number' => $lotNumber,
            'expiry_date' => $this->normalizeDate($payload['expiry_date'] ?? null),
            'serial_number' => $serialNumber,
            'quantity' => $serialNumber !== null ? '1' : $quantity,
        ]);

        return $state;
    }

    /**
     * @param  array{lot_existed: bool, serial_existed: bool}  $trackedBefore
     */
    private function recordStock(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        StockMovement $movement,
        MigrationStagingRow $row,
        string $productCode,
        array $trackedBefore,
        string $totalCost,
        int $branchId,
    ): void {
        $this->recorder->record($batch, $movement, $context->userId, metadata: [
            'entity_type' => MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
            'row_number' => (int) $row->row_number,
            'product_code' => $productCode,
            'quantity' => (string) $movement->quantity_in,
            'total_cost' => $totalCost,
            'branch_id' => $branchId,
        ]);

        foreach ($movement->lotAllocations()->get() as $allocation) {
            if ($allocation->product_serial_id !== null) {
                $serial = ProductSerial::query()->find($allocation->product_serial_id);

                if ($serial !== null) {
                    $this->recorder->record(
                        $batch,
                        $serial,
                        $context->userId,
                        $trackedBefore['serial_existed'] ? 'updated' : 'created',
                        ['serial_number' => $serial->serial_number],
                    );
                }

                continue;
            }

            $lot = $allocation->product_lot_id !== null ? ProductLot::query()->find($allocation->product_lot_id) : null;

            if ($lot !== null) {
                $this->recorder->record(
                    $batch,
                    $lot,
                    $context->userId,
                    $trackedBefore['lot_existed'] ? 'updated' : 'created',
                    [
                        'lot_number' => $lot->lot_number,
                        'quantity' => (string) $allocation->quantity,
                    ],
                );
            }
        }
    }
}
