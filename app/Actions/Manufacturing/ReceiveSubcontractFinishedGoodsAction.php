<?php

namespace App\Actions\Manufacturing;

use App\Actions\AccountingPosting\PostSubcontractConversionCostJournalAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\DocumentLotAllocation;
use App\Models\GoodsReceipt;
use App\Models\SubcontractOrder;
use App\Services\Manufacturing\SubcontractGoodsReceiptScopeValidator;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Terima barang jadi dari subkontraktor (T6B-PR6, #1344): in_progress -> completed bila selesai.
 *
 * Satu transaksi atomik dengan kunci baris order: kuantitas sisa divalidasi ulang di bawah kunci,
 * `goods_receipts` + item dibuat, stok diposting lewat {@see StockPostingService}, jurnal biaya
 * konversi (DR 11300 / CR 11320) dibuat, lalu `quantity_returned`/`quantity_scrap` baris order
 * diperbarui. Scrap tidak menambah stok (pola scrap produksi: kuantitas dicatat, bukan movement
 * masuk); hanya kuantitas diterima yang masuk ledger.
 */
class ReceiveSubcontractFinishedGoodsAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly SubcontractOrderGuard $guard,
        private readonly SubcontractGoodsReceiptScopeValidator $validator,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PostSubcontractConversionCostJournalAction $journal,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(SubcontractOrder $order, array $data): GoodsReceipt
    {
        return TransactionRetrier::run(function () use ($order, $data): GoodsReceipt {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertReceivable($locked);

            $normalized = $this->validator->validate($locked, $data);
            $receiptDate = Carbon::parse($normalized['received_at'])->startOfDay();
            $conversionCost = BcMath::round($normalized['conversion_cost'], 2);

            $receipt = GoodsReceipt::query()->create([
                'gr_number' => $this->resolveNumber($locked, $receiptDate),
                'purchase_order_id' => null,
                'subcontract_order_id' => $locked->id,
                'warehouse_id' => $normalized['warehouse_id'],
                'receipt_date' => $receiptDate->toDateString(),
                'status' => 'confirmed',
                'notes' => $locked->notes,
                'currency' => 'IDR',
                'exchange_rate' => '1',
                'base_total_cost' => $conversionCost,
                'subcontract_conversion_cost' => $conversionCost,
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
                'created_by' => Auth::id(),
            ]);

            foreach ($normalized['items'] as $line) {
                $goodsReceiptItem = $receipt->items()->create([
                    'purchase_order_item_id' => null,
                    'subcontract_order_item_id' => $line['order_item']->id,
                    'product_id' => $line['product']->id,
                    'unit_id' => (int) $line['product']->unit_id,
                    'quantity_received' => BcMath::round(bcadd($line['received_qty'], $line['scrap_qty'], 4), 2),
                    'quantity_accepted' => BcMath::round($line['received_qty'], 2),
                    'quantity_rejected' => BcMath::round($line['scrap_qty'], 2),
                    'unit_price' => BcMath::round($line['unit_cost'], 2),
                    'notes' => null,
                ]);

                if ($line['product_lot'] !== null) {
                    DocumentLotAllocation::query()->create([
                        'document_item_type' => 'goods_receipt_items',
                        'document_item_id' => (int) $goodsReceiptItem->getKey(),
                        'product_lot_id' => $line['product_lot']->id,
                        'lot_number' => $line['product_lot']->lot_number,
                        'expiry_date' => $line['product_lot']->expiry_date?->toDateString(),
                        'quantity' => BcMath::round($line['received_qty'], 2),
                    ]);
                }
            }

            $this->stock->postSubcontractFinishedGoodsReceipt($receipt, $normalized['warehouse_bin_id']);

            $journal = $this->journal->execute($receipt->refresh(), $locked);

            if ($journal !== null) {
                $receipt->forceFill(['journal_entry_id' => $journal->id])->save();
            }

            foreach ($normalized['items'] as $line) {
                $orderItem = $line['order_item'];

                $orderItem->forceFill([
                    'quantity_returned' => bcadd((string) $orderItem->quantity_returned, $line['received_qty'], 4),
                    'quantity_scrap' => bcadd((string) $orderItem->quantity_scrap, $line['scrap_qty'], 4),
                ])->save();
            }

            if ($this->allItemsSettled($locked)) {
                $this->guard->transition($locked, SubcontractOrder::STATUS_COMPLETED);
            }

            return $receipt->refresh();
        }, 'concurrency.conflict');
    }

    private function resolveNumber(SubcontractOrder $order, Carbon $receiptDate): string
    {
        return $this->numbers->execute(
            documentType: 'goods_receipt',
            prefix: 'GR',
            branchId: $order->branch_id !== null ? (int) $order->branch_id : null,
            date: $receiptDate,
            companyId: (int) $order->company_id,
            existingModel: GoodsReceipt::class,
            numberColumn: 'gr_number',
        );
    }

    private function allItemsSettled(SubcontractOrder $order): bool
    {
        $order->load('items');

        if ($order->items->isEmpty()) {
            return false;
        }

        foreach ($order->items as $item) {
            $settled = bcadd((string) $item->quantity_returned, (string) $item->quantity_scrap, 4);

            if (bccomp($settled, (string) $item->quantity_sent, 4) < 0) {
                return false;
            }
        }

        return true;
    }
}
