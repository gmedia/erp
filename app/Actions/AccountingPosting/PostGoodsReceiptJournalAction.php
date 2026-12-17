<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostGoodsReceiptJournalAction
{
    use ConvertsJournalLinesToBaseCurrency;

    public const INVENTORY_ACCOUNT_CODE = '11300';

    public const AP_CONTROL_ACCOUNT_CODE = '21100';

    /**
     * Akun perantara penerimaan barang (GR/IR). GR mengkredit akun ini, bukan AP;
     * bill atas GR yang membalikkannya lalu mengkredit AP.
     */
    public const GRIR_CONTROL_ACCOUNT_CODE = '21150';

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(GoodsReceipt $goodsReceipt): ?JournalEntry
    {
        if ($goodsReceipt->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $goodsReceipt->journalEntry()->first();

            return $existing;
        }

        if ($goodsReceipt->status !== 'confirmed') {
            return null;
        }

        return DB::transaction(function () use ($goodsReceipt): JournalEntry {
            $goodsReceipt->loadMissing('items', 'warehouse');

            if ($goodsReceipt->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot post a goods receipt with no items.',
                ]);
            }

            $entryDate = $goodsReceipt->receipt_date->format('Y-m-d');
            $inventoryAccount = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);
            $grirAccount = $this->resolveControlAccount->execute(self::GRIR_CONTROL_ACCOUNT_CODE, $entryDate);

            $total = '0.0000';

            foreach ($goodsReceipt->items as $item) {
                /** @var GoodsReceiptItem $item */
                $total = bcadd(
                    $total,
                    bcmul((string) $item->quantity_accepted, (string) $item->unit_price, 4),
                    4,
                );
            }

            $total = BcMath::round($total, 2);

            if (bccomp($total, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot post a goods receipt with zero or negative total value.',
                ]);
            }

            // T2A-PR4 (#1020) / T8A-PR1 (#1635): dokumen valas dikonversi ke mata uang dasar
            // memakai kurs GR sendiri; IDR murni tidak berubah (baseConverterFor = null).
            $toBase = $this->baseConverterFor(
                $goodsReceipt->currency,
                (string) $goodsReceipt->exchange_rate,
                $entryDate,
            );
            $baseTotal = $toBase !== null ? $toBase($total) : $total;

            $memo = "GR {$goodsReceipt->gr_number}";

            $lines = [
                [
                    'account_id' => $inventoryAccount->id,
                    'debit' => $baseTotal,
                    'credit' => 0,
                    'memo' => $memo,
                ],
                [
                    'account_id' => $grirAccount->id,
                    'debit' => 0,
                    'credit' => $baseTotal,
                    'memo' => $memo,
                ],
            ];

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $goodsReceipt->gr_number,
                'description' => "Goods Receipt {$goodsReceipt->gr_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => GoodsReceipt::class,
                'source_id' => $goodsReceipt->id,
                'branch_id' => $goodsReceipt->warehouse->branch_id,
                'lines' => $lines,
            ]);

            $goodsReceipt->forceFill([
                'journal_entry_id' => $journalEntry->id,
                'base_total_cost' => $baseTotal,
            ])->save();

            return $journalEntry;
        });
    }
}
