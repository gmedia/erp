<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\JournalEntry;
use App\Models\LandedCost;
use App\Models\LandedCostAllocation;
use App\Models\LandedCostLine;
use Illuminate\Support\Facades\DB;

/**
 * Jurnal landed cost (T2B-PR7, #1015, blueprint §3.3).
 *
 *   Dr Persediaan           11300 — SUM(inventory_amount), cabang gudang GR (fallback cabang LandedCost)
 *   Dr Beban Pokok Penjualan 51000 — SUM(cogs_amount), cabang LandedCost
 *   Cr akun kredit baris biaya — base_amount per baris, cabang LandedCost
 *
 * Bila cabang gudang berbeda dari cabang LandedCost, CreateJournalEntryAction menyisipkan baris
 * penyeimbang `1999-IBC` per cabang secara otomatis (InterBranchClearingService).
 *
 * Pemanggil WAJIB memegang kunci baris LandedCost dan memastikan status masih draft.
 */
class PostLandedCostJournalAction
{
    public const INVENTORY_ACCOUNT_CODE = '11300';

    public const COGS_ACCOUNT_CODE = '51000';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(LandedCost $landedCost): ?JournalEntry
    {
        $landedCost->loadMissing(['allocations.warehouse', 'lines']);

        $inventoryByBranch = $this->inventoryAmountsByBranch($landedCost);
        $cogsTotal = $this->sumAllocations($landedCost, 'cogs_amount');

        $memo = "Landed Cost {$landedCost->landed_cost_number}";

        $creditLines = $landedCost->lines
            ->filter(fn (LandedCostLine $line): bool => bccomp((string) $line->base_amount, '0', 2) > 0)
            ->map(fn (LandedCostLine $line): array => [
                'account_id' => (int) $line->credit_account_id,
                'branch_id' => (int) $landedCost->branch_id,
                'debit' => 0.0,
                'credit' => (float) $line->base_amount,
                'memo' => $memo,
            ])
            ->values()
            ->all();

        if ($creditLines === []) {
            return null;
        }

        return DB::transaction(function () use ($landedCost, $inventoryByBranch, $cogsTotal, $creditLines, $memo): JournalEntry {
            $entryDate = $landedCost->cost_date->format('Y-m-d');
            $inventoryAccount = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $entryDate);
            $cogsAccount = $this->resolveControlAccount->execute(self::COGS_ACCOUNT_CODE, $entryDate);

            $debitLines = [];

            foreach ($inventoryByBranch as $branchId => $amount) {
                if (bccomp($amount, '0', 2) > 0) {
                    $debitLines[] = [
                        'account_id' => $inventoryAccount->id,
                        'branch_id' => $branchId,
                        'debit' => (float) $amount,
                        'credit' => 0.0,
                        'memo' => $memo,
                    ];
                }
            }

            if (bccomp($cogsTotal, '0', 2) > 0) {
                $debitLines[] = [
                    'account_id' => $cogsAccount->id,
                    'branch_id' => (int) $landedCost->branch_id,
                    'debit' => (float) $cogsTotal,
                    'credit' => 0.0,
                    'memo' => $memo,
                ];
            }

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $landedCost->landed_cost_number,
                'description' => "Landed Cost {$landedCost->landed_cost_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => LandedCost::class,
                'source_id' => $landedCost->id,
                'branch_id' => (int) $landedCost->branch_id,
                'lines' => [...$debitLines, ...$creditLines],
            ]);

            return $journalEntry;
        });
    }

    /**
     * Porsi persediaan dikelompokkan per cabang gudang GR (fallback cabang LandedCost), dengan
     * presisi BCMath scale 2 agar jumlah baris jurnal sama dengan total alokasi.
     *
     * @return array<int, string> branch_id => jumlah
     */
    private function inventoryAmountsByBranch(LandedCost $landedCost): array
    {
        $totals = [];

        foreach ($landedCost->allocations as $allocation) {
            /** @var LandedCostAllocation $allocation */
            $warehouseBranchId = $allocation->warehouse->branch_id;
            $branchId = (int) ($warehouseBranchId ?? $landedCost->branch_id);
            $totals[$branchId] = bcadd($totals[$branchId] ?? '0', (string) $allocation->inventory_amount, 2);
        }

        return $totals;
    }

    private function sumAllocations(LandedCost $landedCost, string $column): string
    {
        $total = '0';

        foreach ($landedCost->allocations as $allocation) {
            /** @var LandedCostAllocation $allocation */
            $total = bcadd($total, (string) $allocation->{$column}, 2);
        }

        return $total;
    }
}
