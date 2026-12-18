<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\Manufacturing\ProductionOrderGuard;
use App\Models\JournalEntry;
use App\Models\ProductionOrder;
use App\Models\StockMovement;
use App\Support\Accounting\BcMath;
use App\Support\Accounting\DepartmentPostingRule;

/**
 * Jurnal penyelesaian produksi (T4B-PR3b, #1094), seluruhnya BCMath:
 *
 *   DR Persediaan barang jadi (11300)   = nilai movement output (kuantitas jadi x biaya ledger)
 *   CR WIP (11320)                      = material_cost
 *   CR Overhead dibebankan (51100)      = overhead_cost
 *   DR/CR Varians produksi (51200)      = selisih (material + overhead) - nilai output; positif = DR (tidak
 *                                         menguntungkan), negatif = CR (menguntungkan)
 *
 * Total DR selalu sama dengan total CR. Departemen order hanya melekat pada baris beban/pendapatan
 * (51100/51200) lewat DepartmentPostingRule, tidak pernah pada baris neraca (11300/11320).
 * Fail-closed: periode terkunci atau akun/setting tidak terkonfigurasi -> 422. Biaya nol seluruhnya tidak
 * menghasilkan jurnal (null).
 */
class PostProductionCompletionJournalAction
{
    public const OVERHEAD_SETTING_KEY = 'manufacturing_overhead_applied_account_id';

    public const OVERHEAD_FALLBACK_CODE = '51100';

    public const VARIANCE_SETTING_KEY = 'manufacturing_variance_account_id';

    public const VARIANCE_FALLBACK_CODE = '51200';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ProductionOrderGuard $guard,
    ) {}

    /**
     * Mengisi `variance_cost`, `total_cost`, dan `completion_journal_entry_id` order. Pemanggil mengisi
     * `material_cost` dan `overhead_cost` lebih dulu dan menyimpan status.
     */
    public function execute(ProductionOrder $order, string $completionDate, StockMovement $outputMovement): ?JournalEntry
    {
        $this->guard->assertPostingDateOpen($completionDate, $order->company_id, $order->branch_id);

        $materialCost = bcadd((string) $order->material_cost, '0', 2);
        $overheadCost = bcadd((string) $order->overhead_cost, '0', 2);
        $totalCost = bcadd($materialCost, $overheadCost, 2);
        $finishedValue = BcMath::round(bcmul((string) $outputMovement->quantity_in, (string) $outputMovement->unit_cost, 6), 2);
        $variance = bcsub($totalCost, $finishedValue, 2);

        if (bccomp($totalCost, '0', 2) === 0 && bccomp($finishedValue, '0', 2) === 0) {
            $order->forceFill(['variance_cost' => '0.00', 'total_cost' => '0.00'])->save();

            return null;
        }

        $coaVersion = $this->resolveControlAccount->resolveVersion($completionDate);
        $inventory = $this->resolveControlAccount->execute(PostProductionWipJournalAction::INVENTORY_ACCOUNT_CODE, $completionDate);
        $wip = $this->resolveControlAccount->resolveSettingAccount(PostProductionWipJournalAction::WIP_SETTING_KEY, PostProductionWipJournalAction::WIP_FALLBACK_CODE, $coaVersion->id);
        $overhead = $this->resolveControlAccount->resolveSettingAccount(self::OVERHEAD_SETTING_KEY, self::OVERHEAD_FALLBACK_CODE, $coaVersion->id);
        $varianceAccount = $this->resolveControlAccount->resolveSettingAccount(self::VARIANCE_SETTING_KEY, self::VARIANCE_FALLBACK_CODE, $coaVersion->id);

        $memo = "Completion {$order->order_number}";
        $departmentId = $order->department_id !== null ? (int) $order->department_id : null;
        $zero = '0.00';

        $lines = [];

        if (bccomp($finishedValue, '0', 2) > 0) {
            $lines[] = ['account_id' => $inventory->id, 'debit' => $finishedValue, 'credit' => $zero, 'memo' => $memo];
        }

        if (bccomp($materialCost, '0', 2) > 0) {
            $lines[] = ['account_id' => $wip->id, 'debit' => $zero, 'credit' => $materialCost, 'memo' => $memo];
        }

        if (bccomp($overheadCost, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $overhead->id,
                'department_id' => DepartmentPostingRule::resolve($departmentId, $overhead->type),
                'debit' => $zero,
                'credit' => $overheadCost,
                'memo' => $memo,
            ];
        }

        if (bccomp($variance, '0', 2) !== 0) {
            $unfavorable = bccomp($variance, '0', 2) > 0;
            $lines[] = [
                'account_id' => $varianceAccount->id,
                'department_id' => DepartmentPostingRule::resolve($departmentId, $varianceAccount->type),
                'debit' => $unfavorable ? $variance : $zero,
                'credit' => $unfavorable ? $zero : ltrim($variance, '-'),
                'memo' => $memo,
            ];
        }

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $completionDate,
            'reference' => $order->order_number,
            'description' => "Production completion {$order->order_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => ProductionOrder::class,
            'source_id' => $order->id,
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'lines' => $lines,
        ]);

        $order->forceFill([
            'variance_cost' => $variance,
            'total_cost' => $totalCost,
            'completion_journal_entry_id' => $journal->id,
        ])->save();

        return $journal;
    }

    /**
     * Jurnal penyelesaian multi-output (co-product/by-product, T9B-PR3 #1683).
     *
     * DR Persediaan (11300) = jumlah `round_2(quantity_in x unit_cost)` setiap movement output, sehingga
     * nilai GL 11300 sama dengan valuasi persediaan. CR WIP (11320) = `material_cost`, CR Overhead
     * dibebankan (51100) = `overhead_cost`, dan selisih terhadap total biaya diserap ke Varians produksi
     * (51200) agar total debit = total kredit.
     *
     * @param  iterable<int, StockMovement>  $outputMovements
     */
    public function executeForMultipleOutputs(ProductionOrder $order, string $completionDate, iterable $outputMovements): ?JournalEntry
    {
        $this->guard->assertPostingDateOpen($completionDate, $order->company_id, $order->branch_id);

        $materialCost = bcadd((string) $order->material_cost, '0', 2);
        $overheadCost = bcadd((string) $order->overhead_cost, '0', 2);
        $totalCost = bcadd($materialCost, $overheadCost, 2);

        $finishedValue = '0.00';

        foreach ($outputMovements as $movement) {
            $value = BcMath::round(bcmul((string) $movement->quantity_in, (string) $movement->unit_cost, 6), 2);
            $finishedValue = bcadd($finishedValue, $value, 2);
        }

        $variance = bcsub($totalCost, $finishedValue, 2);

        if (bccomp($totalCost, '0', 2) === 0 && bccomp($finishedValue, '0', 2) === 0) {
            $order->forceFill(['variance_cost' => '0.00', 'total_cost' => '0.00'])->save();

            return null;
        }

        $coaVersion = $this->resolveControlAccount->resolveVersion($completionDate);
        $inventory = $this->resolveControlAccount->execute(PostProductionWipJournalAction::INVENTORY_ACCOUNT_CODE, $completionDate);
        $wip = $this->resolveControlAccount->resolveSettingAccount(PostProductionWipJournalAction::WIP_SETTING_KEY, PostProductionWipJournalAction::WIP_FALLBACK_CODE, $coaVersion->id);
        $overhead = $this->resolveControlAccount->resolveSettingAccount(self::OVERHEAD_SETTING_KEY, self::OVERHEAD_FALLBACK_CODE, $coaVersion->id);
        $varianceAccount = $this->resolveControlAccount->resolveSettingAccount(self::VARIANCE_SETTING_KEY, self::VARIANCE_FALLBACK_CODE, $coaVersion->id);

        $memo = "Completion {$order->order_number}";
        $departmentId = $order->department_id !== null ? (int) $order->department_id : null;
        $zero = '0.00';

        $lines = [];

        if (bccomp($finishedValue, '0', 2) > 0) {
            $lines[] = ['account_id' => $inventory->id, 'debit' => $finishedValue, 'credit' => $zero, 'memo' => $memo];
        }

        if (bccomp($materialCost, '0', 2) > 0) {
            $lines[] = ['account_id' => $wip->id, 'debit' => $zero, 'credit' => $materialCost, 'memo' => $memo];
        }

        if (bccomp($overheadCost, '0', 2) > 0) {
            $lines[] = [
                'account_id' => $overhead->id,
                'department_id' => DepartmentPostingRule::resolve($departmentId, $overhead->type),
                'debit' => $zero,
                'credit' => $overheadCost,
                'memo' => $memo,
            ];
        }

        if (bccomp($variance, '0', 2) !== 0) {
            $unfavorable = bccomp($variance, '0', 2) > 0;
            $lines[] = [
                'account_id' => $varianceAccount->id,
                'department_id' => DepartmentPostingRule::resolve($departmentId, $varianceAccount->type),
                'debit' => $unfavorable ? $variance : $zero,
                'credit' => $unfavorable ? $zero : ltrim($variance, '-'),
                'memo' => $memo,
            ];
        }

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $completionDate,
            'reference' => $order->order_number,
            'description' => "Production completion {$order->order_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => ProductionOrder::class,
            'source_id' => $order->id,
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'lines' => $lines,
        ]);

        $order->forceFill([
            'variance_cost' => $variance,
            'total_cost' => $totalCost,
            'completion_journal_entry_id' => $journal->id,
        ])->save();

        return $journal;
    }
}
