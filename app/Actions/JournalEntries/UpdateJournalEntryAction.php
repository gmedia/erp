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

                app(AssertPeriodOpenForPostingAction::class)->execute(
                    $fiscalYear->id,
                    $entryDate,
                    $locked->company_id,
                    $locked->branch_id,
                    $bookCode,
                );

                // Pindah tahun fiskal: nomor jurnal harus mengikuti seri tahun fiskal baru.
                // Tanpa ini nomor JV-<tahun lama>-* tertinggal di FY baru dan bertabrakan
                // dengan nomor baru yang diterbitkan CreateJournalEntryAction untuk FY asal.
                if ((int) $locked->fiscal_year_id !== (int) $fiscalYear->id) {
                    $oldFiscalYearName = FiscalYear::query()
                        ->whereKey($locked->fiscal_year_id)
                        ->value('name');
                    $prefix = $this->entryNumberPrefix(
                        (string) $locked->entry_number,
                        is_string($oldFiscalYearName) ? $oldFiscalYearName : null,
                        $bookCode,
                    );
                    $entryPrefix = $prefix . $fiscalYear->name . '-';

                    $lastEntry = JournalEntry::query()
                        ->where('entry_number', 'like', $entryPrefix . '%')
                        ->lockForUpdate()
                        ->orderBy('entry_number', 'desc')
                        ->first();

                    $lastSequence = $lastEntry !== null
                        ? (int) substr((string) $lastEntry->entry_number, strlen($entryPrefix))
                        : 0;

                    $locked->entry_number = $entryPrefix
                        . str_pad((string) ($lastSequence + 1), 5, '0', STR_PAD_LEFT);
                }

                $locked->fiscal_year_id = $fiscalYear->id;
            }

            $normalizedLines = $this->clearing->normalizeLines($data['lines']);
            $this->clearing->assertLinesBalanced($normalizedLines, __('journal_entry.lines_not_balanced'));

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

            $resolvedLines = $this->clearing->resolveLinesForPersistence(
                $normalizedLines,
                $locked->branch_id,
                $locked->fiscal_year_id,
            );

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

    /**
     * Prefix nomor jurnal dari nomor lama (mis. JV-2027-00001 -> JV-), agar seri
     * penomoran khusus (IFRS-JV-, REC-) tetap dipertahankan saat pindah tahun fiskal.
     */
    private function entryNumberPrefix(string $currentNumber, ?string $oldFiscalYearName, string $bookCode): string
    {
        if ($oldFiscalYearName !== null && $oldFiscalYearName !== '') {
            $position = strrpos($currentNumber, $oldFiscalYearName . '-');

            if ($position !== false) {
                return substr($currentNumber, 0, $position);
            }
        }

        return $bookCode === 'STATUTORY' ? 'JV-' : "{$bookCode}-JV-";
    }
}
