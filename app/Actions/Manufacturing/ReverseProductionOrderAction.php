<?php

namespace App\Actions\Manufacturing;

use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Models\ProductionOrder;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;

/**
 * Balik perintah produksi (T4B-PR3b, #1094): dari `in_progress` atau `completed` menjadi `cancelled`.
 *
 * Atomik: movement output/konsumsi dibalik (lot ikut dibalik, saldo dihitung ulang), jurnal penyelesaian lalu
 * jurnal WIP dibalik pada `reversal_date`, status menjadi `cancelled` dan alasan dicatat di catatan order.
 * `reversal_date` tidak boleh sebelum tanggal mulai/selesai aktual dan harus di periode terbuka.
 */
class ReverseProductionOrderAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly ReverseDocumentJournalAction $reverseJournal,
        private readonly ProductionOrderGuard $guard,
    ) {}

    public function execute(ProductionOrder $order, string $reversalDate, string $reason): ProductionOrder
    {
        return TransactionRetrier::run(function () use ($order, $reversalDate, $reason): ProductionOrder {
            /** @var ProductionOrder $locked */
            $locked = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! in_array($locked->status, [ProductionOrder::STATUS_IN_PROGRESS, ProductionOrder::STATUS_COMPLETED], true)) {
                $this->guard->assertStatus($locked, ProductionOrder::STATUS_IN_PROGRESS, 'manufacturing.production_order_not_reversible');
            }

            $notBefore = max(
                $locked->actual_start_date?->toDateString() ?? '',
                $locked->actual_end_date?->toDateString() ?? '',
            );
            $this->guard->assertNotBefore($reversalDate, $notBefore === '' ? null : $notBefore, 'manufacturing.production_order_date_before_start');
            $this->guard->assertPostingDateOpen($reversalDate, $locked->company_id, $locked->branch_id);

            $this->stock->reverseProductionOrder($locked, $reversalDate);

            foreach ([$locked->completion_journal_entry_id, $locked->wip_journal_entry_id] as $journalEntryId) {
                if ($journalEntryId !== null) {
                    $this->reverseJournal->execute(
                        $locked,
                        $locked->order_number,
                        'Production Order',
                        $reversalDate,
                        journalEntryId: (int) $journalEntryId,
                    );
                }
            }

            $note = "Reversed {$reversalDate}: {$reason}";

            $locked->forceFill([
                'status' => ProductionOrder::STATUS_CANCELLED,
                'notes' => $locked->notes === null || $locked->notes === '' ? $note : $locked->notes . "\n" . $note,
            ])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}
