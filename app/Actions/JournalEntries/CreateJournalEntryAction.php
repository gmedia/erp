<?php

namespace App\Actions\JournalEntries;

use App\Actions\Concerns\AssertsJournalLineAccounts;
use App\Actions\Concerns\ResolvesJournalCompany;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Services\InterBranchClearingService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Database\TransactionRetrier;
use App\Support\Projects\ProjectCostTagGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateJournalEntryAction
{
    use AssertsJournalLineAccounts, ResolvesJournalCompany;

    public function __construct(
        private InterBranchClearingService $clearing,
    ) {}

    /**
     * Create a journal entry with its lines.
     *
     * Optional keys (all backward compatible):
     * - status: 'draft'|'posted' (default 'draft'). When 'posted', posted_by/posted_at are
     *   filled and the entry is balance-verified before saving.
     * - journal_type: e.g. 'general', 'adjusting', 'closing', 'recurring', 'system'.
     * - branch_id: owning branch resolved by the caller; null for company-wide entries.
     * - source_type, source_id: morph reference to the originating document.
     * - entry_number_prefix: prefix nomor jurnal (default 'JV-'). Urutan dihitung per prefix dan tahun fiskal.
     * - validate_accounts: true memeriksa akun aktif COA untuk semua status (default: hanya posted).
     */
    /**
     * @param  bool  $isPeriodClosingEntry  Hanya ClosePeriodAction/ReopenPeriodAction (lewat
     *                                      ReverseDocumentJournalAction) yang boleh mengirim true.
     *                                      Bukan dari $data, agar payload jurnal manual tidak bisa
     *                                      melewati penguncian periode (#423).
     * @param  bool  $allowGroupAccounts  Hanya ReverseDocumentJournalAction yang boleh mengirim true,
     *                                    agar pembalik baris asli ke akun kelompok selalu diterima (#437).
     *                                    Bukan dari $data, agar payload API tidak bisa mengaktifkannya.
     * @param  int|null  $projectBranchId  Cakupan cabang untuk tag proyek (T4C-PR3a, #1105); null = tanpa batas cabang.
     * @param  bool  $allowClosedProjects  Hanya jalur pembalikan PHP-only: baris bertag proyek selesai/dibatalkan
     *                                     tetap boleh dibalik agar netting profitabilitas tetap nol.
     */
    public function execute(
        array $data,
        bool $isPeriodClosingEntry = false,
        bool $allowGroupAccounts = false,
        ?int $projectBranchId = null,
        bool $allowClosedProjects = false,
    ): JournalEntry {
        $status = $data['status'] ?? 'draft';
        $bookCode = BookQueryScope::normalizeBookCode($data['book_code'] ?? 'STATUTORY');
        $entryNumberPrefix = $data['entry_number_prefix'] ?? 'JV-';

        if ($bookCode !== 'STATUTORY' && ! str_starts_with($entryNumberPrefix, "{$bookCode}-")) {
            $entryNumberPrefix = "{$bookCode}-" . $entryNumberPrefix;
        }

        $validateAccounts = ($data['validate_accounts'] ?? false) || $status === 'posted';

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

        if ($status === 'posted' && bccomp($totalDebit, $totalCredit, 2) !== 0) {
            throw ValidationException::withMessages([
                'lines' => 'Journal entry is not balanced (debit must equal credit).',
            ]);
        }

        $companyId = $this->resolveJournalCompanyId($normalizedLines, $data['branch_id'] ?? null, $data['company_id'] ?? null);

        // T4C-PR3a (#1105): tag proyek per baris (opsional); lintas proyek/perusahaan -> 422.
        ProjectCostTagGuard::assertLines($normalizedLines, $companyId, 'lines', $projectBranchId, $allowClosedProjects);

        if ($validateAccounts) {
            $this->assertLinesUseActiveAccounts($normalizedLines, $data['entry_date']);
        }

        return TransactionRetrier::run(function () use (
            $data,
            $normalizedLines,
            $status,
            $bookCode,
            $isPeriodClosingEntry,
            $allowGroupAccounts,
            $entryNumberPrefix,
            $companyId,
        ) {
            $entryDate = $data['entry_date'];

            $fiscalYear = FiscalYear::where('start_date', '<=', $entryDate)
                ->where('end_date', '>=', $entryDate)
                ->lockForUpdate()
                ->first();

            if (! $fiscalYear) {
                throw ValidationException::withMessages([
                    'entry_date' => __('journal_entry.fiscal_year_missing'),
                ]);
            }

            if (! $fiscalYear->isOpen()) {
                throw ValidationException::withMessages([
                    'entry_date' => __('journal_entry.fiscal_year_closed'),
                ]);
            }

            if (! $isPeriodClosingEntry) {
                app(AssertPeriodOpenForPostingAction::class)->execute($fiscalYear->id, $entryDate, $companyId, $data['branch_id'] ?? null, $bookCode);
            }

            // Sebelum baris jurnal ditulis, agar saldo posted yang dibaca belum memuat jurnal ini.
            // Ada di dalam callback sehingga ikut terulang pada setiap percobaan TransactionRetrier.
            if (! $allowGroupAccounts) {
                $this->assertGroupAccountLinesReduceBalance($normalizedLines, $bookCode, $companyId);
            }

            // Generate Entry Number
            // We use max() instead of count() to handle deletions correctly (gaps in sequence)
            // Format: JV-{Year}-XXXXX
            // Batasi ke prefix JV-<tahun> agar entri non-JV (mis. saldo
            // awal REC-) tidak merusak urutan nomor.
            $entryPrefix = $entryNumberPrefix . $fiscalYear->name . '-';

            $lastEntry = JournalEntry::where('fiscal_year_id', $fiscalYear->id)
                ->where('entry_number', 'like', $entryPrefix . '%')
                ->lockForUpdate()
                ->orderBy('entry_number', 'desc')
                ->first();

            if ($lastEntry) {
                $parts = explode('-', $lastEntry->entry_number);
                $lastSequence = intval(end($parts));
                $count = $lastSequence + 1;
            } else {
                $count = 1;
            }

            $entryNumber = $entryPrefix . str_pad((string) $count, 5, '0', STR_PAD_LEFT);

            $userId = Auth::id();

            $attributes = [
                'fiscal_year_id' => $fiscalYear->id,
                'entry_number' => $entryNumber,
                'entry_date' => $data['entry_date'],
                'reference' => $data['reference'] ?? null,
                'description' => $data['description'],
                'status' => $status,
                'journal_type' => $data['journal_type'] ?? 'general',
                'branch_id' => $data['branch_id'] ?? null,
                'company_id' => $companyId,
                'book_code' => $bookCode,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'created_by' => $userId,
            ];

            if ($status === 'posted') {
                $attributes['posted_by'] = $userId;
                $attributes['posted_at'] = now();
            }

            $journalEntry = JournalEntry::create($attributes);

            $headerBranchId = $data['branch_id'] ?? null;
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

            $clearingAccountId = $this->clearing->resolveAccountIdForFiscalYear($fiscalYear->id);
            $resolvedLines = $this->clearing->inject($resolvedLines, $clearingAccountId);
            $this->clearing->assertBalancedPerBranch($resolvedLines);

            foreach ($resolvedLines as $lineData) {
                $journalEntry->lines()->create([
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

            return $journalEntry;
        });
    }
}
