<?php

namespace App\Services\Banking\SnapBi;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\SnapBiConnection;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tarik mutasi intraday SNAP BI ke BankStatementImport (T7B2-PR2, #1621).
 *
 * Non-destruktif: hanya membuat header `BankStatementImport` (`driver = 'snap_bi'`)
 * dan baris `BankStatementLine` yang belum ada (dedup `line_hash` per perusahaan+rekening).
 * Tidak pernah memposting jurnal GL dan tidak pernah membuat baris yatim tanpa header.
 */
class PullSnapBiBankStatementAction
{
    public function __construct(
        private readonly SnapBiClient $client,
        private readonly ReconciliationCompanyResolver $companyResolver,
    ) {}

    /**
     * @return array{import: BankStatementImport, imported_rows: int, skipped_duplicates: int}
     */
    public function execute(
        SnapBiConnection $connection,
        BankReconciliation $reconciliation,
        string $fromDate,
        string $toDate,
        int $actorUserId,
    ): array {
        $this->assertReconciliationMatchesConnection($connection, $reconciliation);
        $this->assertReconciliationOpen($reconciliation);

        try {
            $entries = $this->client->pullStatementEntries($connection, $fromDate, $toDate);
        } catch (Throwable $exception) {
            $connection->forceFill([
                'last_synced_at' => now(),
                'last_sync_status' => 'failed',
                'last_sync_summary' => Str::limit($exception->getMessage(), 500, ''),
            ])->save();

            throw $exception;
        }

        $externalId = (string) Str::ulid();

        return TransactionRetrier::run(function () use (
            $connection,
            $reconciliation,
            $entries,
            $actorUserId,
            $fromDate,
            $toDate,
            $externalId,
        ): array {
            $lockedReconciliation = BankReconciliation::query()
                ->whereKey($reconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertReconciliationOpen($lockedReconciliation);

            $bankAccountId = (int) $lockedReconciliation->account_id;

            if ($bankAccountId !== (int) $connection->bank_account_id) {
                throw $this->accountMismatch();
            }

            $companyId = (int) $connection->company_id;
            Account::query()->whereKey($bankAccountId)->lockForUpdate()->firstOrFail();

            $candidates = $this->buildCandidates($entries, $companyId, $bankAccountId);
            $import = BankStatementImport::query()->create([
                'company_id' => $companyId,
                'bank_reconciliation_id' => $lockedReconciliation->id,
                'bank_account_id' => $bankAccountId,
                'driver' => SnapBiConnection::DRIVER_SNAP_BI,
                'file_path' => "snap-bi://{$connection->ulid}/{$externalId}",
                'original_filename' => "snap-bi-{$fromDate}-{$toDate}.json",
                'imported_rows_count' => 0,
                'skipped_duplicates_count' => 0,
                'total_debit' => '0.00',
                'total_credit' => '0.00',
                'imported_by_user_id' => $actorUserId,
            ]);

            $inserted = $this->insertLines(
                $import,
                $lockedReconciliation,
                $companyId,
                $bankAccountId,
                $candidates,
            );
            $importedRows = $inserted['imported'];
            $skippedDuplicates = max(0, count($candidates) - $importedRows);

            $import->update([
                'imported_rows_count' => $importedRows,
                'skipped_duplicates_count' => $skippedDuplicates,
                'total_debit' => $inserted['total_debit'],
                'total_credit' => $inserted['total_credit'],
            ]);

            $connection->forceFill([
                'last_synced_at' => now(),
                'last_sync_status' => 'success',
                'last_sync_summary' => "Imported {$importedRows} row(s), skipped {$skippedDuplicates} duplicate(s).",
            ])->save();

            return [
                'import' => $import->refresh(),
                'imported_rows' => $importedRows,
                'skipped_duplicates' => $skippedDuplicates,
            ];
        }, 'concurrency.conflict');
    }

    private function assertReconciliationMatchesConnection(
        SnapBiConnection $connection,
        BankReconciliation $reconciliation,
    ): void {
        $companyId = $this->companyResolver->resolve($reconciliation);

        if ($companyId !== (int) $connection->company_id) {
            throw $this->accountMismatch();
        }

        if ((int) $reconciliation->account_id !== (int) $connection->bank_account_id) {
            throw $this->accountMismatch();
        }
    }

    private function assertReconciliationOpen(BankReconciliation $reconciliation): void
    {
        if (
            in_array($reconciliation->status, ['completed', 'cancelled'], true)
            || $reconciliation->journal_entry_id !== null
        ) {
            throw ApiErrorException::translated(
                422,
                'snap_bi.reconciliation_closed',
                'snap_bi.reconciliation_closed',
            );
        }
    }

    /**
     * @param  list<array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }>  $entries
     * @return list<array<string, mixed>>
     */
    private function buildCandidates(array $entries, int $companyId, int $bankAccountId): array
    {
        $occurrences = [];
        $candidates = [];

        foreach ($entries as $entry) {
            $debit = (string) $entry['debit_amount'];
            $credit = (string) $entry['credit_amount'];
            $description = (string) $entry['description'];
            $identity = $this->identityKey(
                $companyId,
                $bankAccountId,
                $entry,
                $debit,
                $credit,
                $description,
            );
            $occurrence = $occurrences[$identity] ?? 0;
            $occurrences[$identity] = $occurrence + 1;

            $candidates[] = [
                'transaction_date' => (string) $entry['transaction_date'],
                'value_date' => $entry['value_date'],
                'reference_number' => $entry['reference_number'],
                'description' => $description,
                'debit_amount' => $debit,
                'credit_amount' => $credit,
                'net_amount' => bcsub($credit, $debit, 2),
                'running_balance' => $entry['running_balance'],
                'line_hash' => hash('sha256', $identity . "\x1F" . $occurrence),
            ];
        }

        return $candidates;
    }

    /**
     * Identitas baris identik dengan impor berkas (T5B-PR8) agar dedup lintas jalur konsisten.
     *
     * @param  array{transaction_date: string, reference_number: string|null}  $entry
     */
    private function identityKey(
        int $companyId,
        int $bankAccountId,
        array $entry,
        string $debit,
        string $credit,
        string $description,
    ): string {
        $parts = [
            $companyId,
            $bankAccountId,
            $entry['transaction_date'],
            $entry['reference_number'] ?? '',
            $debit,
            $credit,
            $this->normalizeDescription($description),
        ];

        return implode("\x1F", array_map(static fn (mixed $part): string => (string) $part, $parts));
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{imported: int, total_debit: string, total_credit: string}
     */
    private function insertLines(
        BankStatementImport $import,
        BankReconciliation $bankReconciliation,
        int $companyId,
        int $bankAccountId,
        array $candidates,
    ): array {
        $now = now();
        $rows = array_map(static fn (array $candidate): array => [
            'ulid' => (string) Str::ulid(),
            'company_id' => $companyId,
            'bank_reconciliation_id' => $bankReconciliation->id,
            'bank_statement_import_id' => $import->id,
            'bank_account_id' => $bankAccountId,
            ...$candidate,
            'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
            'matched_journal_entry_line_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $candidates);

        $freshRows = [];

        foreach (array_chunk($rows, 500) as $batch) {
            $existing = BankStatementLine::query()
                ->where('company_id', $companyId)
                ->where('bank_account_id', $bankAccountId)
                ->whereIn('line_hash', array_column($batch, 'line_hash'))
                ->pluck('line_hash')
                ->map(static fn (mixed $hash): string => (string) $hash)
                ->flip()
                ->all();

            foreach ($batch as $row) {
                if (! isset($existing[(string) $row['line_hash']])) {
                    $freshRows[] = $row;
                }
            }
        }

        $totalDebit = array_reduce(
            $freshRows,
            static fn (string $carry, array $row): string => bcadd($carry, (string) $row['debit_amount'], 2),
            '0.00',
        );
        $totalCredit = array_reduce(
            $freshRows,
            static fn (string $carry, array $row): string => bcadd($carry, (string) $row['credit_amount'], 2),
            '0.00',
        );

        foreach (array_chunk($freshRows, 500) as $chunk) {
            BankStatementLine::query()->insert($chunk);
        }

        return [
            'imported' => count($freshRows),
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
        ];
    }

    private function normalizeDescription(string $description): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($description)) ?? trim($description);

        return mb_strtolower($normalized, 'UTF-8');
    }

    private function accountMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'snap_bi.account_mismatch',
            'snap_bi.account_mismatch',
        );
    }
}
