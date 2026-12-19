<?php

namespace App\Actions\PeriodClosings;

use App\Actions\AccountBalances\RecalculateAccountBalancesAction;
use App\Exceptions\ApiErrorException;
use App\Models\AccountingBook;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Services\InterBranchClearingService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClosePeriodAction
{
    public function __construct(
        private RecalculateAccountBalancesAction $recalculate,
        private InterBranchClearingService $clearing,
    ) {}

    public function execute(PeriodClosing $periodClosing): PeriodClosing
    {
        return DB::transaction(function () use ($periodClosing): PeriodClosing {
            $locked = PeriodClosing::query()
                ->whereKey($periodClosing->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isClosed()) {
                throw ValidationException::withMessages([
                    'status' => 'Period is already closed.',
                ]);
            }

            $companyId = $locked->company_id !== null ? (int) $locked->company_id : null;
            $bookCode = BookQueryScope::normalizeBookCode($locked->book_code ?? 'STATUTORY');
            $month = $locked->period_month ?? 12;

            $this->assertBaseLeadingBookClosed($locked, $companyId, $bookCode);

            $this->recalculate->execute(
                $locked->fiscal_year_id,
                $month,
                $locked->period_year,
                $companyId,
                $bookCode,
            );
            $entry = $locked->isAnnual()
                ? $this->createAnnualClosingEntry($locked, $bookCode)
                : null;

            $locked->update([
                'status' => 'closed',
                'closed_by' => auth()->id(),
                'closed_at' => now(),
                'closing_journal_entry_id' => $entry?->id,
            ]);

            if (! $locked->isAnnual()) {
                $locked->update(['net_income' => $this->monthlyNetIncome($locked, $bookCode)]);
            }

            return $locked->refresh()->load([
                'fiscalYear',
                'closingJournalEntry',
                'retainedEarningsAccount',
                'closedBy',
                'reopenedBy',
                'creator',
            ]);
        });
    }

    private function assertBaseLeadingBookClosed(PeriodClosing $periodClosing, ?int $companyId, string $bookCode): void
    {
        if ($bookCode === AccountingBook::CODE_STATUTORY) {
            return;
        }

        $bookQuery = AccountingBook::query()->where('code', $bookCode);

        if ($companyId !== null) {
            $bookQuery->where('company_id', $companyId);
        }

        $book = $bookQuery->first();

        if (! $book instanceof AccountingBook || $book->ledger_mode !== AccountingBook::MODE_EXTENSION) {
            return;
        }

        $rawBase = trim((string) ($book->base_book_code ?? ''));
        $baseBookCode = $rawBase === ''
            ? AccountingBook::CODE_STATUTORY
            : BookQueryScope::normalizeBookCode($rawBase);

        $baseClosing = PeriodClosing::query()
            ->where('book_code', $baseBookCode)
            ->where('fiscal_year_id', $periodClosing->fiscal_year_id)
            ->where('status', 'closed');

        if ($companyId === null) {
            $baseClosing->whereNull('company_id');
        } else {
            $baseClosing->where('company_id', $companyId);
        }

        $baseClosing->where(function ($query) use ($periodClosing): void {
            $query->where(function ($same) use ($periodClosing): void {
                $same->where('closing_type', $periodClosing->closing_type)
                    ->where('period_year', $periodClosing->period_year);

                if ($periodClosing->period_month === null) {
                    $same->whereNull('period_month');
                } else {
                    $same->where('period_month', $periodClosing->period_month);
                }
            })->orWhere('closing_type', 'annual');
        });

        if (! $baseClosing->exists()) {
            throw ApiErrorException::translated(
                422,
                'period_closing.base_leading_book_not_closed',
                'period_closing.base_leading_book_not_closed',
            );
        }
    }

    private function createAnnualClosingEntry(PeriodClosing $periodClosing, string $bookCode): JournalEntry
    {
        $companyId = $periodClosing->company_id !== null ? (int) $periodClosing->company_id : null;
        $entry = JournalEntry::create([
            'fiscal_year_id' => $periodClosing->fiscal_year_id,
            'company_id' => $periodClosing->company_id,
            'book_code' => $bookCode,
            'entry_number' => ($bookCode === 'STATUTORY' ? 'CL-' : "{$bookCode}-CL-") . $periodClosing->id . '-' . now()->format('YmdHis') . '-' . Str::random(6),
            'entry_date' => $periodClosing->fiscalYear->end_date->toDateString(),
            'reference' => 'Period Closing #' . $periodClosing->id,
            'description' => 'Annual closing entry',
            'status' => 'posted',
            'journal_type' => 'closing',
            'source_type' => PeriodClosing::class,
            'source_id' => $periodClosing->id,
            'created_by' => auth()->id(),
            'posted_by' => auth()->id(),
            'posted_at' => now(),
        ]);

        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.fiscal_year_id', $periodClosing->fiscal_year_id)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.journal_type', '<>', 'closing')
            ->whereIn('accounts.type', ['revenue', 'expense']);

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);
        BookQueryScope::applyLayerOnly($query, 'journal_entries.book_code', $bookCode);

        $rows = $query
            ->groupBy('journal_entry_lines.account_id', 'journal_entry_lines.branch_id', 'accounts.name')
            ->select('journal_entry_lines.account_id', 'journal_entry_lines.branch_id', 'accounts.name')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as debit_total')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) as credit_total')
            ->get();

        $lines = [];
        $netByBranch = [];

        foreach ($rows as $row) {
            $netCents = $this->toCents($row->debit_total) - $this->toCents($row->credit_total);
            if ($netCents === 0) {
                continue;
            }

            $branchKey = $row->branch_id === null ? 'null' : (string) $row->branch_id;
            $netByBranch[$branchKey] = ($netByBranch[$branchKey] ?? 0) + $netCents;

            $lines[] = [
                'account_id' => $row->account_id,
                'branch_id' => $row->branch_id,
                'debit' => $netCents < 0 ? $this->fromCents(-$netCents) : '0.00',
                'credit' => $netCents > 0 ? $this->fromCents($netCents) : '0.00',
                'memo' => 'Close ' . $row->name,
            ];
        }

        $netIncomeCents = 0;
        foreach ($netByBranch as $branchKey => $branchNet) {
            $netIncomeCents -= $branchNet;
            $branchId = $branchKey === 'null' ? null : (int) $branchKey;

            $lines[] = [
                'account_id' => $periodClosing->retained_earnings_account_id,
                'branch_id' => $branchId,
                'debit' => $branchNet > 0 ? $this->fromCents($branchNet) : '0.00',
                'credit' => $branchNet < 0 ? $this->fromCents(-$branchNet) : '0.00',
                'memo' => 'Close net income to retained earnings',
            ];
        }

        $clearingAccountId = $this->clearing->resolveAccountIdForFiscalYear($periodClosing->fiscal_year_id);
        $lines = $this->clearing->inject($lines, $clearingAccountId);
        $this->clearing->assertBalancedPerBranch($lines);

        foreach ($lines as $line) {
            $entry->lines()->create([
                'account_id' => $line['account_id'],
                'branch_id' => $line['branch_id'] ?? null,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'memo' => $line['memo'] ?? null,
            ]);
        }

        $periodClosing->update(['net_income' => $netIncomeCents / 100]);

        return $entry;
    }

    /**
     * Laba bersih satu bulan dari jurnal posted (revenue - expense, bukan jurnal penutup).
     * Revenue normal kredit dan expense normal debit, sehingga credit - debit = laba bersih.
     */
    private function monthlyNetIncome(PeriodClosing $periodClosing, string $bookCode): float
    {
        $companyId = $periodClosing->company_id !== null ? (int) $periodClosing->company_id : null;

        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.fiscal_year_id', $periodClosing->fiscal_year_id)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.journal_type', '<>', 'closing')
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->whereYear('journal_entries.entry_date', $periodClosing->period_year)
            ->whereMonth('journal_entries.entry_date', $periodClosing->period_month);

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);
        BookQueryScope::apply($query, 'journal_entries.book_code', $companyId, $bookCode);

        $net = $query
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit - journal_entry_lines.debit), 0) as net')
            ->value('net');

        return round((float) $net, 2);
    }

    private function toCents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    private function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
