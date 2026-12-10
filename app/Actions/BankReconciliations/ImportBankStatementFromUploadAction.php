<?php

namespace App\Actions\BankReconciliations;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\ChunkedUpload;
use App\Services\Banking\BankStatementParserManager;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Impor mutasi bank dari token chunk upload ke BankReconciliation (T5B-PR8, #1300).
 *
 * - Token divalidasi di FormRequest (`UploadTokenRule`, purpose `bank_statement_import`).
 * - Rekonsiliasi + rekening bank dikunci (`lockForUpdate`) sebelum berkas dipromosikan,
 *   sehingga impor bersamaan per rekening terserialkan dan `insert()` ketat aman.
 * - Baris duplikat dilewati lewat `line_hash` deterministik (unique per perusahaan + rekening).
 * - Semua total dihitung di PHP dengan BCMath (tanpa float, tanpa agregasi SQL).
 */
class ImportBankStatementFromUploadAction
{
    public function __construct(
        private readonly BankStatementParserManager $parsers,
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{import: BankStatementImport, imported_rows: int, skipped_duplicates: int}
     */
    public function execute(
        BankReconciliation $bankReconciliation,
        int $companyId,
        string $uploadId,
        string $driver,
        array $options,
        int $userId,
    ): array {
        return TransactionRetrier::run(function () use (
            $bankReconciliation,
            $companyId,
            $uploadId,
            $driver,
            $options,
            $userId,
        ): array {
            // Kunci rekonsiliasi + rekening sebelum promosi: status dapat berubah (mis. complete)
            // di antara validasi controller dan impor, dan impor bersamaan harus terserialkan.
            $lockedReconciliation = BankReconciliation::query()
                ->whereKey($bankReconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                in_array($lockedReconciliation->status, ['completed', 'cancelled'], true)
                || $lockedReconciliation->journal_entry_id !== null
            ) {
                throw ValidationException::withMessages([
                    'status' => __('bank_statement_import.reconciliation_closed', [
                        'status' => $lockedReconciliation->status,
                    ]),
                ]);
            }

            $bankAccountId = (int) $lockedReconciliation->account_id;

            Account::query()->whereKey($bankAccountId)->lockForUpdate()->firstOrFail();

            $upload = ChunkedUpload::query()->find($uploadId);

            if ($upload === null || $upload->purpose !== 'bank_statement_import') {
                throw ValidationException::withMessages(['upload_id' => [__('upload.token_invalid')]]);
            }

            $promotedPath = $this->promoteUpload->execute($uploadId, 'bank_statement_import');
            $disk = Storage::disk(PromoteChunkedUploadAction::diskFor('bank_statement_import'));
            $contents = $disk->get($promotedPath);

            if (! is_string($contents)) {
                throw new RuntimeException(__('bank_statement_import.file_missing'));
            }

            $parser = $this->parsers->driver($driver);

            try {
                $rows = $parser->parse($contents, $options);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['upload_id' => [$exception->getMessage()]]);
            }

            if ($rows === []) {
                throw ValidationException::withMessages([
                    'upload_id' => [__('bank_statement_import.no_rows')],
                ]);
            }

            $candidates = $this->buildCandidates($rows, $companyId, $bankAccountId);

            $import = BankStatementImport::query()->create([
                'company_id' => $companyId,
                'bank_reconciliation_id' => $lockedReconciliation->id,
                'bank_account_id' => $bankAccountId,
                'driver' => $parser->name(),
                'file_path' => $promotedPath,
                'original_filename' => (string) $upload->original_name,
                'imported_rows_count' => 0,
                'skipped_duplicates_count' => 0,
                'total_debit' => '0.00',
                'total_credit' => '0.00',
                'imported_by_user_id' => $userId,
            ]);

            $inserted = $this->insertLines($import, $lockedReconciliation, $companyId, $bankAccountId, $candidates);
            $importedRows = $inserted['imported'];
            $skippedDuplicates = max(0, count($candidates) - $importedRows);

            $import->update([
                'imported_rows_count' => $importedRows,
                'skipped_duplicates_count' => $skippedDuplicates,
                'total_debit' => $inserted['total_debit'],
                'total_credit' => $inserted['total_credit'],
            ]);

            return [
                'import' => $import->refresh(),
                'imported_rows' => $importedRows,
                'skipped_duplicates' => $skippedDuplicates,
            ];
        }, 'concurrency.conflict');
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
     * }>  $rows
     * @return list<array<string, mixed>>
     */
    private function buildCandidates(array $rows, int $companyId, int $bankAccountId): array
    {
        $occurrences = [];
        $candidates = [];

        foreach ($rows as $row) {
            $debit = (string) $row['debit_amount'];
            $credit = (string) $row['credit_amount'];
            $net = bcsub($credit, $debit, 2);

            $normalizedDescription = $this->normalizeDescription((string) $row['description']);
            $identity = implode("\x1F", [
                (string) $companyId,
                (string) $bankAccountId,
                (string) $row['transaction_date'],
                (string) ($row['reference_number'] ?? ''),
                $debit,
                $credit,
                $normalizedDescription,
            ]);

            $occurrence = $occurrences[$identity] ?? 0;
            $occurrences[$identity] = $occurrence + 1;

            $candidates[] = [
                ...$row,
                'line_hash' => hash('sha256', $identity . "\x1F" . $occurrence),
                'net_amount' => $net,
                // Jangan memfabrikasi saldo berjalan: null bila berkas tidak punya kolom balance.
                'running_balance' => $row['running_balance'],
            ];
        }

        return $candidates;
    }

    /**
     * Insert baris yang benar-benar baru (strict insert, bukan insertOrIgnore) dan
     * jumlahkan total debit/kredit di PHP dengan BCMath atas baris yang terinsert.
     *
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
        $rows = [];

        foreach ($candidates as $candidate) {
            $rows[] = [
                'ulid' => (string) Str::ulid(),
                'company_id' => $companyId,
                'bank_reconciliation_id' => $bankReconciliation->id,
                'bank_statement_import_id' => $import->id,
                'bank_account_id' => $bankAccountId,
                'transaction_date' => $candidate['transaction_date'],
                'value_date' => $candidate['value_date'],
                'reference_number' => $candidate['reference_number'],
                'description' => $candidate['description'],
                'debit_amount' => $candidate['debit_amount'],
                'credit_amount' => $candidate['credit_amount'],
                'net_amount' => $candidate['net_amount'],
                'running_balance' => $candidate['running_balance'],
                'line_hash' => $candidate['line_hash'],
                'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
                'matched_journal_entry_line_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $existingHashes = [];

        foreach (array_chunk(array_column($rows, 'line_hash'), 1000) as $hashChunk) {
            $found = BankStatementLine::query()
                ->where('company_id', $companyId)
                ->where('bank_account_id', $bankAccountId)
                ->whereIn('line_hash', $hashChunk)
                ->pluck('line_hash');

            foreach ($found as $hash) {
                $existingHashes[(string) $hash] = true;
            }
        }

        $newRows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ! isset($existingHashes[(string) $row['line_hash']]),
        ));

        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($newRows as $row) {
            $totalDebit = bcadd($totalDebit, (string) $row['debit_amount'], 2);
            $totalCredit = bcadd($totalCredit, (string) $row['credit_amount'], 2);
        }

        foreach (array_chunk($newRows, 500) as $chunk) {
            // Lock rekonsiliasi + rekening menserialkan impor per rekening bank;
            // unique (company_id, bank_account_id, line_hash) adalah jaring pengaman terakhir.
            BankStatementLine::query()->insert($chunk);
        }

        return [
            'imported' => count($newRows),
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
        ];
    }

    private function normalizeDescription(string $description): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($description)) ?? trim($description);

        return mb_strtolower($normalized, 'UTF-8');
    }
}
