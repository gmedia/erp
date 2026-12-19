<?php

namespace App\Actions\JournalEntries;

use App\Actions\Concerns\ResolvesJournalCompany;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\InterBranchClearingService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Projects\ProjectCostTagGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateJournalEntryAction
{
    use ResolvesJournalCompany;

    public function __construct(
        private InterBranchClearingService $clearing,
    ) {}

    public function execute(JournalEntry $journalEntry, array $data, ?int $projectBranchId = null): JournalEntry
    {
        return DB::transaction(function () use ($journalEntry, $data, $projectBranchId) {
            $locked = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'posted' || $locked->status === 'void') {
                throw ValidationException::withMessages([
                    'status' => 'Cannot update posted or voided journal entry.',
                ]);
            }

            if (array_key_exists('book_code', $data)) {
                $currentBookCode = BookQueryScope::normalizeBookCode($locked->book_code ?? 'STATUTORY');
                $requestedBookCode = BookQueryScope::normalizeBookCode($data['book_code']);

                if ($requestedBookCode !== $currentBookCode) {
                    throw ApiErrorException::translated(
                        422,
                        'journal_entry.book_code_immutable',
                        'journal_entry.book_code_immutable',
                    );
                }
            }

            $entryDate = $data['entry_date'];
            $oldDate = $locked->entry_date->format('Y-m-d');
            $bookCode = BookQueryScope::normalizeBookCode($locked->book_code ?? 'STATUTORY');

            // Tanggal lama juga harus berada di periode terbuka (#423): jurnal tidak boleh
            // keluar dari periode yang sudah ditutup.
            app(AssertPeriodOpenForPostingAction::class)
                ->execute($locked->fiscal_year_id, $oldDate, $locked->company_id, $locked->branch_id, $bookCode);

            // Check if date changed and if it affects Fiscal Year
            if ($oldDate !== $entryDate) {
                $fiscalYear = FiscalYear::where('start_date', '<=', $entryDate)
                    ->where('end_date', '>=', $entryDate)
                    ->first();

                if (! $fiscalYear) {
                    throw ValidationException::withMessages([
                        'entry_date' => 'No fiscal year found for this date.',
                    ]);
                }

                if (! $fiscalYear->isOpen()) {
                    throw ValidationException::withMessages([
                        'entry_date' => 'Fiscal year is closed or locked.',
                    ]);
                }

                app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $entryDate, $locked->company_id, $locked->branch_id, $bookCode);

                // If fiscal year changed, verify if we should change entry number?
                // For simplicity, we keep entry number or basic logic.
                // But ideally, entry number might need to change or be kept.
                // Let's update fiscal_year_id
                $locked->fiscal_year_id = $fiscalYear->id;
            }

            $normalizedLines = array_map(function (array $line): array {
                $line['debit'] = $this->clearing->normalizeAmount($line['debit'] ?? 0);
                $line['credit'] = $this->clearing->normalizeAmount($line['credit'] ?? 0);

                return $line;
            }, $data['lines']);

            $totalDebit = '0.00';
            $totalCredit = '0.00';
            foreach ($normalizedLines as $line) {
                $totalDebit = bcadd($totalDebit, $line['debit'], 2);
                $totalCredit = bcadd($totalCredit, $line['credit'], 2);
            }

            if (bccomp($totalDebit, $totalCredit, 2) !== 0) {
                throw ValidationException::withMessages([
                    'lines' => __('journal_entry.lines_not_balanced'),
                ]);
            }

            // Setelah guard periode: validasi periode tetap lebih dulu; lintas perusahaan gagal fail-closed.
            $companyId = $this->resolveJournalCompanyId($normalizedLines, $locked->branch_id, $locked->company_id);

            // T4C-PR3a (#1105): tag proyek per baris (opsional); lintas proyek/perusahaan -> 422.
            ProjectCostTagGuard::assertLines($normalizedLines, $companyId, 'lines', $projectBranchId);

            $locked->update([
                'entry_date' => $data['entry_date'],
                'reference' => $data['reference'] ?? null,
                'description' => $data['description'],
                'company_id' => $companyId,
            ]);

            $locked->lines()->delete();

            $headerBranchId = $locked->branch_id;
            $resolvedLines = array_map(
                fn (array $line): array => [
                    'account_id' => $line['account_id'],
                    'branch_id' => $line['branch_id'] ?? $headerBranchId,
                    'department_id' => $line['department_id'] ?? null,
                    'project_id' => $line['project_id'] ?? null,
                    'project_task_id' => $line['project_task_id'] ?? null,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'memo' => $line['memo'] ?? null,
                ],
                $normalizedLines,
            );

            $clearingAccountId = $this->clearing->resolveAccountIdForFiscalYear($locked->fiscal_year_id);
            $resolvedLines = $this->clearing->inject($resolvedLines, $clearingAccountId);
            $this->clearing->assertBalancedPerBranch($resolvedLines);

            foreach ($resolvedLines as $lineData) {
                $locked->lines()->create([
                    'account_id' => $lineData['account_id'],
                    'branch_id' => $lineData['branch_id'] ?? null,
                    'department_id' => $lineData['department_id'] ?? null,
                    'project_id' => $lineData['project_id'] ?? null,
                    'project_task_id' => $lineData['project_task_id'] ?? null,
                    'debit' => $lineData['debit'],
                    'credit' => $lineData['credit'],
                    'memo' => $lineData['memo'] ?? null,
                ]);
            }

            return $locked->refresh();
        });
    }
}
