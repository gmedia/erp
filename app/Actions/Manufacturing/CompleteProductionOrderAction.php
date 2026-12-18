<?php

namespace App\Actions\Manufacturing;

use App\Actions\AccountingPosting\PostProductionCompletionJournalAction;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderOutput;
use App\Services\Manufacturing\JointCostAllocationService;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Collection;

/**
 * Selesaikan produksi (T4B-PR3b, #1094): `in_progress` -> `completed`.
 *
 * Atomik: output barang jadi (`production_output`, biaya aktual = (material + overhead) / kuantitas jadi),
 * jurnal penyelesaian (DR 11300 / CR 11320 / CR 51100 / DR-CR 51200, DR = CR), lalu status order.
 * Overhead default = `standard_overhead_cost` versi BOM x kuantitas order / `standard_batch_size` (BCMath).
 *
 * Process manufacturing (T9B-PR3, #1683): bila order memiliki baris `production_order_outputs`, biaya
 * bersama (material + overhead) dialokasikan ke seluruh output (primary/co-product/by-product) lewat
 * {@see JointCostAllocationService}, setiap output ber-yield > 0 mendapat movement `production_output`
 * sendiri dengan `source_line_id` = id output, dan jurnal penyelesaian memakai
 * {@see PostProductionCompletionJournalAction::executeForMultipleOutputs()}. Order tanpa baris output
 * tetap memakai jalur single-output lama tanpa perubahan perilaku.
 */
class CompleteProductionOrderAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly PostProductionCompletionJournalAction $completionJournal,
        private readonly ProductionOrderGuard $guard,
        private readonly JointCostAllocationService $jointCostAllocation,
    ) {}

    /**
     * @param  array{lot_number?: string|null, expiry_date?: string|null, serial_numbers?: list<string>}|null  $inboundLot
     */
    public function execute(
        ProductionOrder $order,
        string $completionDate,
        string $quantityCompleted,
        ?string $quantityScrapped = null,
        ?string $overheadCost = null,
        ?array $inboundLot = null,
    ): ProductionOrder {
        return TransactionRetrier::run(function () use ($order, $completionDate, $quantityCompleted, $quantityScrapped, $overheadCost, $inboundLot): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertStatus($locked, ProductionOrder::STATUS_IN_PROGRESS, 'manufacturing.production_order_not_in_progress');
            $this->guard->assertNotBefore($completionDate, $locked->actual_start_date?->toDateString(), 'manufacturing.production_order_date_before_start');
            $this->guard->assertPostingDateOpen($completionDate, $locked->company_id, $locked->branch_id);

            $overhead = $overheadCost ?? $this->standardOverhead($locked);

            $outputs = ProductionOrderOutput::query()
                ->where('production_order_id', $locked->id)
                ->orderBy('id')
                ->get();

            if ($outputs->isNotEmpty()) {
                return $this->completeWithOutputs($locked, $completionDate, $outputs, $overhead, $quantityScrapped, $inboundLot);
            }

            $scrapped = $quantityScrapped ?? '0.0000';

            $output = $this->stock->postProductionOutput($locked, $completionDate, $quantityCompleted, $scrapped, $overhead, $inboundLot);

            // Kuantitas selesai mengikuti skala ledger stok (decimal 15,2), bukan input mentah 4 desimal.
            $locked->forceFill([
                'quantity_completed' => $output->quantity_in,
                'quantity_scrapped' => $scrapped,
                'overhead_cost' => $overhead,
            ])->save();

            $this->completionJournal->execute($locked, $completionDate, $output);

            $locked->forceFill([
                'status' => ProductionOrder::STATUS_COMPLETED,
                'actual_end_date' => $completionDate,
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  Collection<int, ProductionOrderOutput>  $outputs
     * @param  array{lot_number?: string|null, expiry_date?: string|null, serial_numbers?: list<string>}|null  $inboundLot
     */
    private function completeWithOutputs(
        ProductionOrder $locked,
        string $completionDate,
        Collection $outputs,
        string $overhead,
        ?string $quantityScrapped,
        ?array $inboundLot,
    ): ProductionOrder {
        $materialCost = bcadd((string) $locked->material_cost, '0', 2);
        $totalJointPool = bcadd($materialCost, $overhead, 2);

        $rows = $outputs->map(static fn (ProductionOrderOutput $output): array => [
            'key' => $output->id,
            'output_role' => (string) $output->output_role,
            'actual_good_qty' => (string) $output->actual_good_qty,
            'allocation_method' => (string) $output->allocation_method,
            'allocation_percent' => $output->allocation_percent !== null ? (string) $output->allocation_percent : null,
            'estimated_selling_price' => (string) $output->estimated_selling_price,
            'separable_further_cost' => (string) $output->separable_further_cost,
            'physical_weight_factor' => (string) $output->physical_weight_factor,
        ])->all();

        $allocation = $this->jointCostAllocation->allocate($totalJointPool, $rows);
        $byId = $outputs->keyBy('id');

        foreach ($allocation as $row) {
            $output = $byId->get($row['key']);

            if ($output === null) {
                continue;
            }

            $output->forceFill([
                'allocated_total_cost' => $row['allocated_total_cost'],
                'allocated_unit_cost' => $row['allocated_unit_cost'],
            ])->save();
        }

        $outputs->load('product');

        $movements = $this->stock->postProductionOutputs(
            $locked,
            $completionDate,
            $outputs,
            $inboundLot['expiry_date'] ?? null,
        );

        $completedQty = '0.0000';

        foreach ($movements as $movement) {
            $completedQty = bcadd($completedQty, bcadd((string) $movement->quantity_in, '0', 4), 4);
        }

        $scrapped = $quantityScrapped;

        if ($scrapped === null) {
            $scrapped = '0.0000';

            foreach ($outputs as $output) {
                $scrapped = bcadd($scrapped, bcadd((string) $output->scrap_qty, '0', 4), 4);
            }
        }

        $locked->forceFill([
            'quantity_completed' => $completedQty,
            'quantity_scrapped' => $scrapped,
            'overhead_cost' => $overhead,
        ])->save();

        $this->completionJournal->executeForMultipleOutputs($locked, $completionDate, $movements);

        $locked->forceFill([
            'status' => ProductionOrder::STATUS_COMPLETED,
            'actual_end_date' => $completionDate,
        ])->save();

        return $locked->refresh();
    }

    /**
     * Overhead standar proporsional: standard_overhead_cost x kuantitas order / standard_batch_size.
     */
    private function standardOverhead(ProductionOrder $order): string
    {
        $version = $order->bomVersion;

        if ($version === null || bccomp((string) $version->standard_batch_size, '0', 4) <= 0) {
            return '0.00';
        }

        $scaled = bcmul((string) $version->standard_overhead_cost, (string) $order->quantity, 6);

        return BcMath::round(bcdiv($scaled, (string) $version->standard_batch_size, 6), 2);
    }
}
