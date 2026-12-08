<?php

namespace App\Actions\Manufacturing;

use App\Actions\AccountingPosting\PostProductionWipJournalAction;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;

/**
 * Keluarkan material produksi (T4B-PR3b, #1094): `released` -> `in_progress`.
 *
 * Satu transaksi atomik dengan kunci baris order: periode dicek lebih dulu (fail-closed), movement
 * `production_consume` + alokasi lot ditulis, jurnal WIP (DR 11320 / CR 11300) dibuat, lalu status dan
 * `actual_start_date` disimpan. Kegagalan di langkah mana pun (stok kurang, periode tertutup, akun GL hilang)
 * membatalkan seluruhnya.
 */
class IssueProductionOrderAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly PostProductionWipJournalAction $wipJournal,
        private readonly ProductionOrderGuard $guard,
    ) {}

    /**
     * @param  array<int, array{id: int, quantity_used?: string|null, product_lot_id?: int|null}>  $itemOverrides
     */
    public function execute(ProductionOrder $order, string $issueDate, array $itemOverrides = []): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order, $issueDate, $itemOverrides): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertStatus($locked, ProductionOrder::STATUS_RELEASED, 'manufacturing.production_order_not_released');
            $this->guard->assertPostingDateOpen($issueDate, $locked->company_id, $locked->branch_id);

            $quantities = [];

            foreach ($itemOverrides as $override) {
                $item = ProductionOrderItem::query()
                    ->where('production_order_id', $locked->id)
                    ->findOrFail($override['id']);

                if (array_key_exists('product_lot_id', $override)) {
                    $item->forceFill(['product_lot_id' => $override['product_lot_id']])->save();
                }

                if (isset($override['quantity_used'])) {
                    $quantities[$item->id] = (string) $override['quantity_used'];
                }
            }

            $this->stock->postProductionConsume($locked, $issueDate, $quantities === [] ? null : $quantities);
            $this->wipJournal->execute($locked, $issueDate);

            $locked->forceFill([
                'status' => ProductionOrder::STATUS_IN_PROGRESS,
                'actual_start_date' => $issueDate,
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}
