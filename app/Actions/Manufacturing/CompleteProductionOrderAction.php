<?php

namespace App\Actions\Manufacturing;

use App\Actions\AccountingPosting\PostProductionCompletionJournalAction;
use App\Models\ProductionOrder;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

/**
 * Selesaikan produksi (T4B-PR3b, #1094): `in_progress` -> `completed`.
 *
 * Atomik: output barang jadi (`production_output`, biaya aktual = (material + overhead) / kuantitas jadi),
 * jurnal penyelesaian (DR 11300 / CR 11320 / CR 51100 / DR-CR 51200, DR = CR), lalu status order.
 * Overhead default = `standard_overhead_cost` versi BOM x kuantitas order / `standard_batch_size` (BCMath).
 */
class CompleteProductionOrderAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly PostProductionCompletionJournalAction $completionJournal,
        private readonly ProductionOrderGuard $guard,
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

            $scrapped = $quantityScrapped ?? '0.0000';
            $overhead = $overheadCost ?? $this->standardOverhead($locked);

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
