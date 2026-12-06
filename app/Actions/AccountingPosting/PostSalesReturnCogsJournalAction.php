<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\PostsCogsJournalLines;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\JournalEntry;
use App\Models\SalesReturn;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal pembalik HPP untuk retur penjualan (T1B-PR8, blueprint §3.3 #3).
 *
 *   Dr Persediaan           11300 — branch_id = cabang gudang penerima (Warehouse)
 *   Cr Beban Pokok Penjualan 51000 — branch_id = cabang penjualan (SalesReturn)
 *
 * Arah kebalikan dari PostDeliveryOrderCogsJournalAction. Bila cabang berbeda, CreateJournalEntryAction
 * menyisipkan penyeimbang `1999-IBC` per cabang. Nilai = jumlah `cogs_amount` seluruh baris retur.
 */
class PostSalesReturnCogsJournalAction
{
    use PostsCogsJournalLines;

    public const COGS_ACCOUNT_CODE = '51000';

    public const INVENTORY_ACCOUNT_CODE = '11300';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
    ) {}

    public function execute(SalesReturn $salesReturn): ?JournalEntry
    {
        if ($salesReturn->cogs_journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = JournalEntry::query()->find($salesReturn->cogs_journal_entry_id);

            return $existing;
        }

        $salesReturn->loadMissing('items', 'warehouse');

        $total = round((float) $salesReturn->items->sum(
            fn ($item): float => (float) $item->cogs_amount,
        ), 2);

        if ($total <= 0) {
            return null;
        }

        return DB::transaction(function () use ($salesReturn, $total): JournalEntry {
            $entryDate = $salesReturn->return_date->format('Y-m-d');
            $inventoryAccount = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);
            $cogsAccount = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $entryDate);

            $journalEntry = $this->postCogsJournal(
                entryDate: $entryDate,
                reference: $salesReturn->return_number,
                description: "Sales Return {$salesReturn->return_number}",
                memo: "SR {$salesReturn->return_number}",
                headerBranchId: (int) $salesReturn->branch_id,
                debitAccountId: $inventoryAccount->id,
                debitBranchId: (int) ($salesReturn->warehouse->branch_id ?? $salesReturn->branch_id),
                creditAccountId: $cogsAccount->id,
                creditBranchId: (int) $salesReturn->branch_id,
                amount: $total,
                sourceType: SalesReturn::class,
                sourceId: $salesReturn->id,
            );

            $salesReturn->forceFill(['cogs_journal_entry_id' => $journalEntry->id])->save();

            return $journalEntry;
        });
    }

    /**
     * Pembalik jurnal HPP saat retur terkonfirmasi dibatalkan. Baris dibalik dari jurnal asli
     * (akun dan cabang sama), tanggal = hari ini. Periode tertutup ditolak CreateJournalEntryAction.
     */
    public function reverse(SalesReturn $salesReturn): ?JournalEntry
    {
        if ($salesReturn->cogs_journal_entry_id === null) {
            return null;
        }

        return $this->reverseDocumentJournal->execute(
            $salesReturn,
            (string) $salesReturn->return_number,
            'SR',
            journalEntryId: $salesReturn->cogs_journal_entry_id,
        );
    }
}
