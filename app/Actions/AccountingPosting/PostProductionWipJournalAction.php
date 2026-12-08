<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\Manufacturing\ProductionOrderGuard;
use App\Models\JournalEntry;
use App\Models\ProductionOrder;

/**
 * Jurnal WIP saat material produksi dikonsumsi (T4B-PR3b, #1094):
 * DR Work in Process (setting `manufacturing_wip_account_id`, 11320) / CR Persediaan (11300)
 * sebesar `material_cost` order. Fail-closed: periode terkunci, akun kontrol/setting hilang -> 422.
 *
 * Dipanggil di dalam transaksi pemanggil (IssueProductionOrderAction) agar stok, jurnal, dan status order atomik.
 * Order dengan `material_cost` 0 tidak membuat jurnal (return null).
 */
class PostProductionWipJournalAction
{
    public const INVENTORY_ACCOUNT_CODE = '11300';

    public const WIP_SETTING_KEY = 'manufacturing_wip_account_id';

    public const WIP_FALLBACK_CODE = '11320';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ProductionOrderGuard $guard,
    ) {}

    public function execute(ProductionOrder $order, string $issueDate): ?JournalEntry
    {
        $this->guard->assertPostingDateOpen($issueDate, $order->company_id, $order->branch_id);

        $materialCost = bcadd((string) $order->material_cost, '0', 2);

        if (bccomp($materialCost, '0', 2) <= 0) {
            return null;
        }

        $coaVersion = $this->resolveControlAccount->resolveVersion($issueDate);
        $inventory = $this->resolveControlAccount->execute(self::INVENTORY_ACCOUNT_CODE, $issueDate);
        $wip = $this->resolveControlAccount->resolveSettingAccount(self::WIP_SETTING_KEY, self::WIP_FALLBACK_CODE, $coaVersion->id);

        $memo = "WIP {$order->order_number}";

        $journal = $this->createJournalEntry->execute([
            'entry_date' => $issueDate,
            'reference' => $order->order_number,
            'description' => "Production material issue {$order->order_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => ProductionOrder::class,
            'source_id' => $order->id,
            'company_id' => $order->company_id,
            'branch_id' => $order->branch_id,
            'lines' => [
                ['account_id' => $wip->id, 'debit' => $materialCost, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $inventory->id, 'debit' => '0.00', 'credit' => $materialCost, 'memo' => $memo],
            ],
        ]);

        $order->forceFill(['wip_journal_entry_id' => $journal->id])->save();

        return $journal;
    }
}
