<?php

namespace App\Actions\JournalEntries;

use App\Actions\Concerns\AssertsJournalLineAccounts;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\JournalEntry;
use App\Support\Company\CompanyQueryScope;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PostJournalAction
{
    use AssertsJournalLineAccounts;

    /**
     * @param  array<int>  $ids
     * @return array{success: int, failures: array<int, string>}
     */
    public function execute(array $ids, ?int $companyId = null, ?int $branchId = null): array
    {
        $results = [
            'success' => 0,
            'failures' => [],
        ];

        $query = JournalEntry::whereIn('id', $ids)
            ->where('status', 'draft')
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->with('lines');
        // T4D-PR3b (#1121): jurnal perusahaan atau cabang lain diperlakukan seperti id tidak ditemukan (anti-oracle).
        CompanyQueryScope::apply($query, $companyId);
        $entries = $query->get();

        foreach ($entries as $entry) {
            try {
                if (! $entry->isBalanced()) {
                    throw new Exception("Journal entry {$entry->entry_number} is not balanced.");
                }

                DB::transaction(function () use ($entry) {
                    app(AssertPeriodOpenForPostingAction::class)
                        ->execute($entry->fiscal_year_id, $entry->entry_date->format('Y-m-d'), $entry->company_id, $entry->branch_id);

                    $lines = $entry->lines->map(fn ($line): array => [
                        'account_id' => $line->account_id,
                        'debit' => $line->debit,
                        'credit' => $line->credit,
                    ])->all();

                    $this->assertLinesUseActiveAccounts($lines, $entry->entry_date->format('Y-m-d'));
                    $this->assertGroupAccountLinesReduceBalance($lines);

                    $entry->update([
                        'status' => 'posted',
                        'posted_at' => now(),
                        'posted_by' => Auth::id(),
                    ]);
                });

                $results['success']++;
            } catch (Exception $e) {
                $results['failures'][$entry->id] = $e->getMessage();
            }
        }

        return $results;
    }
}
