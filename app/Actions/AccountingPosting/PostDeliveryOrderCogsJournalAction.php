<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\DeliveryOrder;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Jurnal HPP/COGS surat jalan (T1B-PR7, blueprint §3.3 #3 & §4.2 #2).
 *
 *   Dr Beban Pokok Penjualan 51000 — branch_id = cabang penjualan (SalesOrder)
 *   Cr Persediaan           11300 — branch_id = cabang gudang pengirim (Warehouse)
 *
 * Bila kedua cabang berbeda, CreateJournalEntryAction + InterBranchClearingService menyisipkan
 * baris penyeimbang `1999-IBC` per cabang secara otomatis. Akun dari ResolveControlAccountAction.
 */
class PostDeliveryOrderCogsJournalAction
{
    public const COGS_ACCOUNT_CODE = '51000';

    public const INVENTORY_ACCOUNT_CODE = '11300';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(DeliveryOrder $deliveryOrder): ?JournalEntry
    {
        if ($deliveryOrder->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $deliveryOrder->journalEntry()->first();

            return $existing;
        }

        $deliveryOrder->loadMissing('items', 'warehouse', 'salesOrder');

        $total = round((float) $deliveryOrder->items->sum(
            fn ($item): float => (float) $item->cogs_amount,
        ), 2);

        if ($total <= 0) {
            return null;
        }

        return DB::transaction(function () use ($deliveryOrder, $total): JournalEntry {
            $entryDate = $deliveryOrder->delivery_date->format('Y-m-d');
            $cogsAccount = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $entryDate);
            $inventoryAccount = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);

            $memo = "DO {$deliveryOrder->delivery_number}";

            $lines = [
                [
                    'account_id' => $cogsAccount->id,
                    'branch_id' => (int) $deliveryOrder->branch_id,
                    'debit' => $total,
                    'credit' => 0,
                    'memo' => $memo,
                ],
                [
                    'account_id' => $inventoryAccount->id,
                    'branch_id' => (int) $deliveryOrder->warehouse->branch_id,
                    'debit' => 0,
                    'credit' => $total,
                    'memo' => $memo,
                ],
            ];

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $deliveryOrder->delivery_number,
                'description' => "Delivery Order {$deliveryOrder->delivery_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => DeliveryOrder::class,
                'source_id' => $deliveryOrder->id,
                'branch_id' => (int) $deliveryOrder->branch_id,
                'lines' => $lines,
            ]);

            $deliveryOrder->forceFill(['journal_entry_id' => $journalEntry->id])->save();

            return $journalEntry;
        });
    }

    /**
     * Jurnal pembalik HPP saat DO yang sudah dikirim dibatalkan. Baris dibalik dari jurnal asli
     * (akun dan cabang sama), tanggal = hari ini. Periode tertutup ditolak oleh CreateJournalEntryAction.
     */
    public function reverse(DeliveryOrder $deliveryOrder): ?JournalEntry
    {
        if ($deliveryOrder->journal_entry_id === null) {
            return null;
        }

        return DB::transaction(function () use ($deliveryOrder): JournalEntry {
            /** @var JournalEntry $original */
            $original = JournalEntry::query()
                ->with('lines')
                ->lockForUpdate()
                ->findOrFail($deliveryOrder->journal_entry_id);

            if ($original->lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => [__('delivery_orders.reversal_no_lines')],
                ]);
            }

            $lines = $original->lines->map(fn ($line): array => [
                'account_id' => $line->account_id,
                'branch_id' => $line->branch_id,
                'debit' => (float) $line->credit,
                'credit' => (float) $line->debit,
                'memo' => __('delivery_orders.reversal_memo', [
                    'memo' => $line->memo ?? $deliveryOrder->delivery_number,
                ]),
            ])->all();

            return $this->createJournalEntry->execute([
                'entry_date' => now()->format('Y-m-d'),
                'reference' => $deliveryOrder->delivery_number,
                'description' => __('delivery_orders.reversal_description', [
                    'number' => $deliveryOrder->delivery_number,
                ]),
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => DeliveryOrder::class,
                'source_id' => $deliveryOrder->id,
                'branch_id' => (int) $deliveryOrder->branch_id,
                'lines' => $lines,
            ]);
        });
    }
}
