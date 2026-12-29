<?php

namespace App\Actions\Reports;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Services\Accounting\OpeningBalanceReader;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class GetGeneralLedgerReportAction
{
    public function __construct(
        private readonly OpeningBalanceReader $openingBalances,
    ) {}

    public function execute(array $filters): Collection
    {
        if (empty($filters['account_id'])) {
            return collect();
        }

        $running = $this->openingBalance($filters);

        return JournalEntryLine::query()
            ->with(['account', 'journalEntry'])
            ->where('account_id', $filters['account_id'])
            ->whereHas('journalEntry', function (Builder $query) use ($filters): void {
                $query->where('status', 'posted');
                CompanyQueryScope::apply($query, $this->companyId($filters));
                BookQueryScope::apply($query, 'journal_entries.book_code', $this->companyId($filters));

                if (! empty($filters['fiscal_year_id'])) {
                    $query->where('fiscal_year_id', $filters['fiscal_year_id']);
                }

                if (! empty($filters['start_date']) && ! empty($filters['end_date'])) {
                    $query->whereBetween('entry_date', [$filters['start_date'], $filters['end_date']]);
                } elseif (! empty($filters['start_date'])) {
                    $query->where('entry_date', '>=', $filters['start_date']);
                } elseif (! empty($filters['end_date'])) {
                    $query->where('entry_date', '<=', $filters['end_date']);
                }

                if (! empty($filters['journal_type'])) {
                    $query->where('journal_type', $filters['journal_type']);
                }
            })
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entry_lines.id')
            ->select('journal_entry_lines.*')
            ->get()
            ->map(function (JournalEntryLine $line) use (&$running): array {
                $running += (float) $line->debit - (float) $line->credit;

                return [
                    'id' => $line->id,
                    'entry_number' => $line->journalEntry->entry_number,
                    'entry_date' => $line->journalEntry->entry_date->format('Y-m-d'),
                    'description' => $line->journalEntry->description,
                    'reference' => $line->journalEntry->reference,
                    'account_id' => $line->account_id,
                    'account_code' => $line->account->code,
                    'account_name' => $line->account->name,
                    'debit' => (float) $line->debit,
                    'credit' => (float) $line->credit,
                    'running_balance' => $running,
                    'memo' => $line->memo,
                ];
            });
    }

    /**
     * Saldo awal memakai rumus trial balance: saldo lintas tahun akun neraca ({@see OpeningBalanceReader})
     * ditambah jurnal tahun fiskal terpilih sebelum start_date. Akun laba rugi hanya menghitung tahun berjalan.
     * Tanpa tahun fiskal, saldo awal = semua jurnal sebelum start_date.
     *
     * Hanya buku STATUTORY, sama dengan Neraca dan Neraca Saldo.
     */
    private function openingBalance(array $filters): float
    {
        $opening = $this->priorYearsBalance($filters);

        if (empty($filters['start_date'])) {
            return $opening;
        }

        $sum = JournalEntryLine::query()
            ->where('account_id', $filters['account_id'])
            ->whereHas('journalEntry', function (Builder $query) use ($filters): void {
                $query->where('status', 'posted')
                    ->where('entry_date', '<', $filters['start_date']);
                CompanyQueryScope::apply($query, $this->companyId($filters));
                BookQueryScope::apply($query, 'journal_entries.book_code', $this->companyId($filters));

                if (! empty($filters['fiscal_year_id'])) {
                    $query->where('fiscal_year_id', $filters['fiscal_year_id']);
                }

                if (! empty($filters['journal_type'])) {
                    $query->where('journal_type', $filters['journal_type']);
                }
            })
            ->selectRaw('COALESCE(SUM(debit), 0) - COALESCE(SUM(credit), 0) as net')
            ->value('net');

        return round($opening + (float) $sum, 2);
    }

    private function priorYearsBalance(array $filters): float
    {
        $fiscalYear = empty($filters['fiscal_year_id']) ? null : FiscalYear::query()->find((int) $filters['fiscal_year_id']);
        $account = Account::query()->with('coaVersion')->find((int) $filters['account_id']);

        if ($fiscalYear === null || $account === null || in_array($account->type, ['revenue', 'expense'], true)) {
            return 0.0;
        }

        $opening = $this->openingBalances->read(
            $fiscalYear,
            $account->coaVersion,
            companyId: $this->companyId($filters),
            journalType: empty($filters['journal_type']) ? null : (string) $filters['journal_type'],
        );

        foreach ($opening['rows'] as $row) {
            if ($row['account_id'] === (int) $account->id) {
                return $row['net'];
            }
        }

        return 0.0;
    }

    /**
     * Perusahaan aktif (T4D-PR3b, #1121) diisi server ke `$filters['company_id']`; null = tanpa batasan.
     *
     * @param  array<string, mixed>  $filters
     */
    private function companyId(array $filters): ?int
    {
        return isset($filters['company_id']) && $filters['company_id'] !== '' ? (int) $filters['company_id'] : null;
    }
}
