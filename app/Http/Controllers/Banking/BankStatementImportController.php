<?php

namespace App\Http\Controllers\Banking;

use App\Actions\BankReconciliations\ImportBankStatementFromUploadAction;
use App\Http\Controllers\Concerns\ResolvesReconciliationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\BankReconciliations\StoreBankStatementImportRequest;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impor mutasi bank ke rekonsiliasi (T5B-PR8, #1300).
 *
 * Endpoint:
 * - POST /api/bank-reconciliations/{bank_reconciliation}/statement-imports
 * - GET  /api/bank-reconciliations/{bank_reconciliation}/statement-lines
 *
 * `bank_reconciliations` legacy belum punya kolom `company_id`; perusahaan record
 * diturunkan dari cabang (baris tanpa cabang mengikuti perusahaan pembuat/default),
 * konsisten dengan `CompanyQueryScope`. Record perusahaan lain ditolak 404.
 */
class BankStatementImportController extends Controller
{
    use ResolvesReconciliationScope {
        getMiddleware as protected reconciliationScopeMiddleware;
    }

    /**
     * Cek visibilitas rekonsiliasi SEBELUM FormRequest memvalidasi payload: ULID milik
     * perusahaan lain harus 404 seragam, bukan 422 `upload_id` yang membocorkan keberadaan.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->reconciliationScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    $bankReconciliation = $request->route('bank_reconciliation');

                    if ($bankReconciliation instanceof BankReconciliation) {
                        $this->assertReconciliationVisible($request, $bankReconciliation);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    public function store(
        StoreBankStatementImportRequest $request,
        BankReconciliation $bankReconciliation,
        ImportBankStatementFromUploadAction $action,
    ): JsonResponse {
        $this->assertReconciliationVisible($request, $bankReconciliation);
        $this->assertImportable($bankReconciliation);

        $result = $action->execute(
            $bankReconciliation,
            $this->activeCompanyId($request),
            $request->string('upload_id')->toString(),
            (string) ($request->validated('driver') ?? BankStatementImport::DRIVER_STANDARD_CSV),
            (array) ($request->validated('options') ?? []),
            (int) $request->user()->id,
        );

        /** @var BankStatementImport $import */
        $import = $result['import'];

        return response()->json([
            'data' => [
                'id' => $import->id,
                'ulid' => $import->ulid,
                'bank_reconciliation_id' => $import->bank_reconciliation_id,
                'bank_account_id' => $import->bank_account_id,
                'driver' => $import->driver,
                'original_filename' => $import->original_filename,
                'file_path' => $import->file_path,
                'imported_rows_count' => $import->imported_rows_count,
                'skipped_duplicates_count' => $import->skipped_duplicates_count,
                'total_debit' => (string) $import->total_debit,
                'total_credit' => (string) $import->total_credit,
                'created_at' => $import->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function lines(Request $request, BankReconciliation $bankReconciliation): JsonResponse
    {
        $this->assertReconciliationVisible($request, $bankReconciliation);

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $matchStatus = $request->query('match_status');

        $lines = BankStatementLine::query()
            ->where('bank_reconciliation_id', $bankReconciliation->id)
            ->when(
                is_string($matchStatus) && in_array($matchStatus, BankStatementLine::MATCH_STATUSES, true),
                fn ($query) => $query->where('match_status', $matchStatus)
            )
            ->with(['bankStatementImport', 'matchedJournalEntryLine.journalEntry'])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->paginate($perPage);

        $statusCounts = BankStatementLine::query()
            ->where('bank_reconciliation_id', $bankReconciliation->id)
            ->selectRaw('match_status, COUNT(*) AS aggregate')
            ->groupBy('match_status')
            ->pluck('aggregate', 'match_status');

        return response()->json([
            'data' => $lines->getCollection()
                ->map(fn (BankStatementLine $line): array => [
                    'id' => $line->id,
                    'ulid' => $line->ulid,
                    'bank_statement_import_id' => $line->bank_statement_import_id,
                    'bank_statement_import_ulid' => $line->bankStatementImport->ulid,
                    'transaction_date' => $line->transaction_date->format('Y-m-d'),
                    'value_date' => $line->value_date?->format('Y-m-d'),
                    'reference_number' => $line->reference_number,
                    'description' => $line->description,
                    'debit_amount' => (string) $line->debit_amount,
                    'credit_amount' => (string) $line->credit_amount,
                    'net_amount' => (string) $line->net_amount,
                    'running_balance' => $line->running_balance !== null ? (string) $line->running_balance : null,
                    'line_hash' => $line->line_hash,
                    'match_status' => $line->match_status,
                    'matched_journal_entry_line_id' => $line->matched_journal_entry_line_id,
                    'matched_journal_entry_line' => $line->matchedJournalEntryLine === null ? null : [
                        'id' => $line->matchedJournalEntryLine->id,
                        'debit' => (string) $line->matchedJournalEntryLine->debit,
                        'credit' => (string) $line->matchedJournalEntryLine->credit,
                        'memo' => $line->matchedJournalEntryLine->memo,
                        'journal_entry' => [
                            'id' => $line->matchedJournalEntryLine->journalEntry->id,
                            'entry_number' => $line->matchedJournalEntryLine->journalEntry->entry_number,
                            'entry_date' => $line->matchedJournalEntryLine->journalEntry->entry_date->format('Y-m-d'),
                            'reference' => $line->matchedJournalEntryLine->journalEntry->reference,
                            'description' => $line->matchedJournalEntryLine->journalEntry->description,
                        ],
                    ],
                    'created_at' => $line->created_at?->toIso8601String(),
                ])
                ->all(),
            'meta' => [
                'current_page' => $lines->currentPage(),
                'per_page' => $lines->perPage(),
                'total' => $lines->total(),
                'last_page' => $lines->lastPage(),
                'status_counts' => [
                    'unmatched' => (int) ($statusCounts[BankStatementLine::MATCH_STATUS_UNMATCHED] ?? 0),
                    'proposed' => (int) ($statusCounts[BankStatementLine::MATCH_STATUS_PROPOSED] ?? 0),
                    'matched' => (int) ($statusCounts[BankStatementLine::MATCH_STATUS_MATCHED] ?? 0),
                    'ignored' => (int) ($statusCounts[BankStatementLine::MATCH_STATUS_IGNORED] ?? 0),
                ],
            ],
        ]);
    }

    private function assertImportable(BankReconciliation $bankReconciliation): void
    {
        if (in_array($bankReconciliation->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => __('bank_statement_import.reconciliation_closed', [
                    'status' => $bankReconciliation->status,
                ]),
            ]);
        }
    }
}
