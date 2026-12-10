<?php

namespace App\Actions\BankReconciliations;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\ChunkedUpload;
use App\Services\Banking\BankStatementParserManager;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Impor mutasi bank dari token chunk upload ke BankReconciliation (T5B-PR8, #1300).
 *
 * - Token divalidasi di FormRequest (`UploadTokenRule`, purpose `bank_statement_import`).
 * - Berkas dipromosikan ke folder privat di dalam transaksi bisnis yang sama.
 * - Baris duplikat dilewati lewat `line_hash` deterministik (unique per perusahaan + rekening).
 * - Semua total dan saldo berjalan dihitung dengan BCMath (tanpa float).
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
            $upload = ChunkedUpload::query()->find($uploadId);

            if ($upload === null || $upload->purpose !== 'bank_statement_import') {
                throw ValidationException::withMessages(['upload_id' => [__('upload.token_invalid')]]);
            }

            $promotedPath = $this->promoteUpload->execute($uploadId, 'bank_statement_import');
            $disk = Storage::disk(PromoteChunkedUploadAction::diskFor('bank_statement_import'));
            $contents = $disk->get($promotedPath);

            if (! is_string($contents)) {
                throw new RuntimeException('Bank statement file is missing after upload promotion.');
            }

            $parser = $this->parsers->driver($driver);

            try {
                $rows = $parser->parse($contents, $options);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['upload_id' => [$exception->getMessage()]]);
            }

            if ($rows === []) {
                throw ValidationException::withMessages([
                    'upload_id' => ['The statement file does not contain any data rows.'],
                ]);
            }

            $bankAccountId = (int) $bankReconciliation->account_id;
            $candidates = $this->buildCandidates($rows, $companyId, $bankAccountId);

            $import = BankStatementImport::query()->create([
                'company_id' => $companyId,
                'bank_reconciliation_id' => $bankReconciliation->id,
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

            $this->insertLines($import, $bankReconciliation, $companyId, $bankAccountId, $candidates);

            $importedRows = BankStatementLine::query()
                ->where('bank_statement_import_id', $import->id)
                ->count();

            $aggregate = DB::table('bank_statement_lines')
                ->where('bank_statement_import_id', $import->id)
                ->selectRaw('COALESCE(SUM(debit_amount), 0) AS total_debit, COALESCE(SUM(credit_amount), 0) AS total_credit')
                ->first();

            $aggregateRow = $aggregate === null ? [] : (array) $aggregate;

            $import->update([
                'imported_rows_count' => $importedRows,
                'skipped_duplicates_count' => max(0, count($candidates) - $importedRows),
                'total_debit' => $this->normalizeDecimal($aggregateRow['total_debit'] ?? null),
                'total_credit' => $this->normalizeDecimal($aggregateRow['total_credit'] ?? null),
            ]);

            return [
                'import' => $import->refresh(),
                'imported_rows' => $importedRows,
                'skipped_duplicates' => max(0, count($candidates) - $importedRows),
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
        $runningBalance = '0.00';

        foreach ($rows as $row) {
            $debit = (string) $row['debit_amount'];
            $credit = (string) $row['credit_amount'];
            $net = bcsub($credit, $debit, 2);
            $runningBalance = bcadd($runningBalance, $net, 2);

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
                'running_balance' => $row['running_balance'] ?? $runningBalance,
            ];
        }

        return $candidates;
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     */
    private function insertLines(
        BankStatementImport $import,
        BankReconciliation $bankReconciliation,
        int $companyId,
        int $bankAccountId,
        array $candidates,
    ): void {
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

        foreach (array_chunk($rows, 500) as $chunk) {
            // Unique `(company_id, bank_account_id, line_hash)` menangani impor ulang/balapan.
            BankStatementLine::query()->insertOrIgnore($chunk);
        }
    }

    private function normalizeDescription(string $description): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($description)) ?? trim($description);

        return mb_strtolower($normalized, 'UTF-8');
    }

    private function normalizeDecimal(mixed $value): string
    {
        $string = match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => '',
        };

        if ($string === '' || ! preg_match('/^[+-]?\d+(?:\.\d+)?$/', $string)) {
            return '0.00';
        }

        return bcadd($string, '0', 2);
    }
}
