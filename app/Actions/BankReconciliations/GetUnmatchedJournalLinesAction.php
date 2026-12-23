<?php

namespace App\Actions\BankReconciliations;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankStatementLine;
use App\Models\JournalEntryLine;
use Illuminate\Support\Collection;

class GetUnmatchedJournalLinesAction
{
    /**
     * @param  int|null  $branchId  cabang pengguna yang terikat satu cabang; null = semua cabang perusahaan
     * @return Collection<int, JournalEntryLine>
     */
    public function execute(
        BankReconciliation $bankReconciliation,
        ?string $search = null,
        ?int $branchId = null,
    ): Collection {
        $companyId = app(ReconciliationCompanyResolver::class)->resolve($bankReconciliation);

        $matchedLineIds = BankReconciliationItem::whereNotNull('journal_entry_line_id')
            ->pluck('journal_entry_line_id')
            ->merge(BankStatementLine::query()->whereNotNull('matched_journal_entry_line_id')->pluck('matched_journal_entry_line_id'))
            ->unique()
            ->values();

        $query = JournalEntryLine::query()
            ->where('journal_entry_lines.account_id', $bankReconciliation->account_id)
            ->when($branchId !== null, fn ($query) => $query->forBranch($branchId))
            ->whereHas('journalEntry', function ($q) use ($bankReconciliation, $companyId): void {
                $q->where('status', 'posted')
                    ->whereBetween('entry_date', [
                        $bankReconciliation->period_start,
                        $bankReconciliation->period_end,
                    ])
                    ->where(function ($companyQuery) use ($companyId): void {
                        if ($companyId === null) {
                            $companyQuery->whereNull('company_id');

                            return;
                        }

                        // Baris legacy tanpa company_id hanya boleh dipakai perusahaan default.
                        $companyQuery->where('company_id', $companyId);

                        if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                            $companyQuery->orWhereNull('company_id');
                        }
                    });
            })
            ->whereNotIn('journal_entry_lines.id', $matchedLineIds)
            ->with(['journalEntry:id,entry_date,reference,description,entry_number']);

        if ($search) {
            $query->where(function ($q) use ($search): void {
                $q->where('memo', 'like', "%{$search}%")
                    ->orWhereHas('journalEntry', function ($jq) use ($search): void {
                        $jq->where('reference', 'like', "%{$search}%")
                            ->orWhere('description', 'like', "%{$search}%");
                    });
            });
        }

        return $query->limit(50)->get();
    }
}
