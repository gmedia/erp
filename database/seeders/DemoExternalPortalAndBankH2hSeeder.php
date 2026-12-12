<?php

namespace Database\Seeders;

use App\Models\ApDisbursementBatch;
use App\Models\ApDisbursementBatchItem;
use App\Models\ApPayment;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JournalEntryLine;
use App\Models\PjapConfig;
use App\Models\PortalAccount;
use App\Models\Supplier;
use App\Models\User;
use App\Support\ExportStorage;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Data awal portal eksternal, rekonsiliasi bank, ekspor H2H AP, dan adapter PJAP (T5B-PR12, #1304).
 *
 * Seluruh baris diturunkan dari master yang sudah ada: perusahaan utama, pelanggan, pemasok,
 * rekonsiliasi bank berjalan, dan pembayaran AP terkonfirmasi. Tidak ada jurnal baru sehingga
 * neraca saldo tetap seimbang. Kunci alami dipakai agar seeder idempoten saat dijalankan ulang.
 *
 * Catatan keamanan:
 * - Portal hanya diaktifkan untuk perusahaan utama; perusahaan lain tetap memakai nilai bawaan
 *   `portal_enabled = false`.
 * - Kata sandi akun portal hanya diisi saat baris dibuat, sehingga seed ulang tidak merotasi
 *   kredensial yang mungkin sudah diubah admin.
 * - Batch H2H diekspor memakai pembuat dan penyetuju berbeda (pemisahan tugas).
 * - Konfigurasi PJAP dibuat nonaktif; ekspor XML/CSV mandiri tetap menjadi jalur utama.
 */
class DemoExternalPortalAndBankH2hSeeder extends Seeder
{
    /**
     * Kata sandi awal akun portal. Dipakai juga oleh E2E portal eksternal.
     */
    public const PORTAL_PASSWORD = 'Portal2026!Aman';

    private const BATCH_EXPORTED = 'H2H-2026-000101';

    private const BATCH_DRAFT = 'H2H-2026-000102';

    public function run(): void
    {
        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($company === null) {
            return;
        }

        $companyId = (int) $company->id;

        // Gerbang portal per perusahaan: hanya perusahaan utama yang dibuka.
        if (! $company->portal_enabled) {
            $company->forceFill(['portal_enabled' => true])->save();
        }

        $adminId = $this->adminUserId();

        $this->seedPortalAccounts($companyId, $adminId);
        $this->seedBankReconciliationRules($companyId);
        $this->seedBankStatementImport($companyId, $adminId);
        $this->seedDisbursementBatches($companyId, $adminId);
        $this->seedPjapConfig($companyId, $adminId);
    }

    private function adminUserId(): ?int
    {
        $id = User::query()
            ->where('email', (string) config('app.admin'))
            ->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        $fallback = User::query()->orderBy('id')->value('id');

        return $fallback === null ? null : (int) $fallback;
    }

    private function seedPortalAccounts(int $companyId, ?int $adminId): void
    {
        $customers = Customer::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->limit(2)
            ->get();

        $suppliers = Supplier::query()
            ->where('company_id', $companyId)
            ->orderBy('id')
            ->limit(2)
            ->get();

        $rows = [];

        if ($customers->has(0)) {
            $rows[] = [
                'portal_type' => PortalAccount::TYPE_CUSTOMER,
                'customer_id' => (int) $customers->get(0)->id,
                'supplier_id' => null,
                'name' => 'Siti Rahmawati',
                'email' => 'siti.rahmawati@example.com',
                'is_active' => true,
            ];
        }

        if ($customers->has(1)) {
            $rows[] = [
                'portal_type' => PortalAccount::TYPE_CUSTOMER,
                'customer_id' => (int) $customers->get(1)->id,
                'supplier_id' => null,
                'name' => 'Rudi Hartono',
                'email' => 'rudi.hartono@example.com',
                'is_active' => false,
            ];
        }

        if ($suppliers->has(0)) {
            $rows[] = [
                'portal_type' => PortalAccount::TYPE_SUPPLIER,
                'customer_id' => null,
                'supplier_id' => (int) $suppliers->get(0)->id,
                'name' => 'Budi Santoso',
                'email' => 'budi.santoso@example.com',
                'is_active' => true,
            ];
        }

        if ($suppliers->has(1)) {
            $rows[] = [
                'portal_type' => PortalAccount::TYPE_SUPPLIER,
                'customer_id' => null,
                'supplier_id' => (int) $suppliers->get(1)->id,
                'name' => 'Dewi Lestari',
                'email' => 'dewi.lestari@example.com',
                'is_active' => false,
            ];
        }

        foreach ($rows as $row) {
            $account = PortalAccount::query()->firstOrNew([
                'company_id' => $companyId,
                'email' => $row['email'],
            ]);

            if (! $account->exists) {
                $account->password = self::PORTAL_PASSWORD;
            }

            $account->fill([
                'company_id' => $companyId,
                'portal_type' => $row['portal_type'],
                'customer_id' => $row['customer_id'],
                'supplier_id' => $row['supplier_id'],
                'name' => $row['name'],
                'is_active' => $row['is_active'],
                'created_by_user_id' => $adminId,
            ])->save();
        }
    }

    private function seedBankReconciliationRules(int $companyId): void
    {
        $bankAccountId = $this->activeBankAccountId();

        $rules = [
            [
                'name' => 'Transfer Masuk Pelanggan',
                'priority' => 10,
                'is_active' => true,
                'date_tolerance_days' => 2,
                'amount_tolerance' => '0.00',
                'reference_pattern' => 'TRF',
                'description_keyword' => 'TRANSFER MASUK',
                'auto_confirm_exact' => true,
            ],
            [
                'name' => 'Biaya Administrasi Bank',
                'priority' => 20,
                'is_active' => true,
                'date_tolerance_days' => 1,
                'amount_tolerance' => '500.00',
                'reference_pattern' => null,
                'description_keyword' => 'BIAYA ADM',
                'auto_confirm_exact' => false,
            ],
            [
                'name' => 'Pencocokan Lama Nonaktif',
                'priority' => 900,
                'is_active' => false,
                'date_tolerance_days' => 7,
                'amount_tolerance' => '1000.00',
                'reference_pattern' => null,
                'description_keyword' => 'PENDAPATAN BUNGA',
                'auto_confirm_exact' => false,
            ],
        ];

        foreach ($rules as $index => $rule) {
            BankReconciliationRule::query()->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'name' => $rule['name'],
                ],
                [
                    ...$rule,
                    'company_id' => $companyId,
                    'bank_account_id' => $index === 0 ? $bankAccountId : null,
                ],
            );
        }
    }

    private function seedBankStatementImport(int $companyId, ?int $adminId): void
    {
        $reconciliation = $this->openBankReconciliation($companyId);

        if ($reconciliation === null || $adminId === null) {
            return;
        }

        $periodStart = $reconciliation->period_start->copy();
        $periodEnd = $reconciliation->period_end->copy();
        $bankAccountId = (int) $reconciliation->account_id;
        $originalFilename = 'mutasi-rekening-' . $periodStart->format('Y-m') . '.csv';
        $filePath = 'banking/statements/' . $periodStart->format('Y-m') . '/' . $originalFilename;

        $journalLines = $this->journalLinesForStatement($bankAccountId, $periodStart, $periodEnd);

        $rows = [
            [
                'date' => $periodStart->copy()->addDays(2),
                'reference' => 'TRF-MASUK-2026',
                'description' => 'Transfer masuk pelanggan',
                'debit' => '0.00',
                'credit' => $journalLines['incoming'] !== null
                    ? (string) $journalLines['incoming']->debit
                    : '25000000.00',
                'journal_line_id' => $journalLines['incoming']?->id,
                'match_status' => $journalLines['incoming'] !== null
                    ? BankStatementLine::MATCH_STATUS_MATCHED
                    : BankStatementLine::MATCH_STATUS_UNMATCHED,
            ],
            [
                'date' => $periodStart->copy()->addDays(3),
                'reference' => 'TRF-KELUAR-2026',
                'description' => 'Pembayaran utang pemasok',
                'debit' => $journalLines['outgoing'] !== null
                    ? (string) $journalLines['outgoing']->credit
                    : '7500000.00',
                'credit' => '0.00',
                'journal_line_id' => $journalLines['outgoing']?->id,
                'match_status' => $journalLines['outgoing'] !== null
                    ? BankStatementLine::MATCH_STATUS_PROPOSED
                    : BankStatementLine::MATCH_STATUS_UNMATCHED,
            ],
            [
                'date' => $periodStart->copy()->addDays(4),
                'reference' => 'ADM-BANK-2026',
                'description' => 'Biaya administrasi bank',
                'debit' => '15000.00',
                'credit' => '0.00',
                'journal_line_id' => null,
                'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
            ],
        ];

        $totalDebit = '0.00';
        $totalCredit = '0.00';
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary stream for the bank statement CSV.');
        }

        fputcsv($stream, ['date', 'description', 'reference', 'debit', 'credit']);

        foreach ($rows as $row) {
            $totalDebit = bcadd($totalDebit, $row['debit'], 2);
            $totalCredit = bcadd($totalCredit, $row['credit'], 2);
            fputcsv($stream, [
                $row['date']->toDateString(),
                $row['description'],
                $row['reference'],
                $row['debit'],
                $row['credit'],
            ]);
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        $import = BankStatementImport::query()->updateOrCreate(
            [
                'company_id' => $companyId,
                'bank_reconciliation_id' => $reconciliation->id,
                'original_filename' => $originalFilename,
            ],
            [
                'bank_account_id' => $bankAccountId,
                'driver' => BankStatementImport::DRIVER_STANDARD_CSV,
                'file_path' => $filePath,
                'imported_rows_count' => count($rows),
                'skipped_duplicates_count' => 0,
                'total_debit' => $totalDebit,
                'total_credit' => $totalCredit,
                'imported_by_user_id' => $adminId,
            ],
        );

        Storage::disk(ExportStorage::privateDiskName())->put($filePath, $csv);

        foreach ($rows as $row) {
            $lineHash = hash('sha256', implode('|', [
                $companyId,
                $bankAccountId,
                $row['date']->toDateString(),
                $row['reference'],
                $row['description'],
                $row['debit'],
                $row['credit'],
            ]));

            BankStatementLine::query()->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'bank_account_id' => $bankAccountId,
                    'line_hash' => $lineHash,
                ],
                [
                    'bank_reconciliation_id' => $reconciliation->id,
                    'bank_statement_import_id' => $import->id,
                    'transaction_date' => $row['date']->toDateString(),
                    'value_date' => $row['date']->toDateString(),
                    'reference_number' => $row['reference'],
                    'description' => $row['description'],
                    'debit_amount' => $row['debit'],
                    'credit_amount' => $row['credit'],
                    'net_amount' => bcsub($row['credit'], $row['debit'], 2),
                    'running_balance' => null,
                    'match_status' => $row['match_status'],
                    'matched_journal_entry_line_id' => $row['journal_line_id'],
                ],
            );
        }
    }

    private function seedDisbursementBatches(int $companyId, ?int $adminId): void
    {
        if ($adminId === null) {
            return;
        }

        $checkerId = $this->checkerUserId($adminId);
        $payments = $this->unbatchedConfirmedPayments($companyId);

        if ($payments->isEmpty()) {
            return;
        }

        $grouped = $payments->groupBy('bank_account_id')
            ->sortByDesc(fn (Collection $rows): int => $rows->count());

        $exportedPayments = $grouped->first(fn (Collection $rows): bool => $rows->count() >= 2);

        if ($exportedPayments !== null && $checkerId !== null) {
            $this->seedDisbursementBatch(
                $companyId,
                self::BATCH_EXPORTED,
                $exportedPayments->take(2)->values(),
                ApDisbursementBatch::STATUS_EXPORTED,
                $adminId,
                $checkerId,
            );

            $payments = $payments->reject(
                fn (ApPayment $payment): bool => $exportedPayments->take(2)->contains('id', $payment->id),
            )->values();
        }

        $draftPayments = $payments
            ->groupBy('bank_account_id')
            ->sortByDesc(fn (Collection $rows): int => $rows->count())
            ->first();

        if ($draftPayments !== null && $draftPayments->isNotEmpty()) {
            $this->seedDisbursementBatch(
                $companyId,
                self::BATCH_DRAFT,
                collect([$draftPayments->first()]),
                ApDisbursementBatch::STATUS_DRAFT,
                $adminId,
                null,
            );
        }
    }

    /**
     * @param  Collection<int, ApPayment>  $payments
     */
    private function seedDisbursementBatch(
        int $companyId,
        string $batchNumber,
        Collection $payments,
        string $status,
        int $preparedBy,
        ?int $approvedBy,
    ): void {
        $existing = ApDisbursementBatch::query()
            ->where('company_id', $companyId)
            ->where('batch_number', $batchNumber)
            ->first();

        if ($existing !== null) {
            return;
        }

        $bankAccountId = (int) $payments->first()->bank_account_id;
        $currency = strtoupper((string) $payments->first()->currency);
        $total = '0.00';

        foreach ($payments as $payment) {
            $total = bcadd($total, (string) $payment->total_amount, 2);
        }

        $exportedAt = $status === ApDisbursementBatch::STATUS_EXPORTED
            ? now()->subDays(3)
            : null;
        $approvedAt = $status === ApDisbursementBatch::STATUS_EXPORTED
            ? now()->subDays(4)
            : null;

        $batch = ApDisbursementBatch::query()->create([
            'company_id' => $companyId,
            'batch_number' => $batchNumber,
            'source_bank_account_id' => $bankAccountId,
            'export_driver' => ApDisbursementBatch::DRIVER_STANDARD_CORPORATE_CSV,
            'currency' => $currency,
            'payments_count' => $payments->count(),
            'total_amount' => $total,
            'status' => $status,
            'prepared_by_user_id' => $preparedBy,
            'approved_by_user_id' => $approvedBy,
            'approved_at' => $approvedAt,
            'exported_at' => $exportedAt,
        ]);

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary stream for the H2H disbursement CSV.');
        }

        fputcsv($stream, ['payment_number', 'beneficiary_name', 'bank_code', 'account_number', 'amount', 'reference']);

        foreach ($payments as $payment) {
            $supplier = Supplier::query()->find($payment->supplier_id);
            $beneficiaryName = $supplier?->name ?? 'Pemasok';
            $bankCode = '014';
            $accountNumber = '8820' . str_pad((string) $payment->supplier_id, 10, '0', STR_PAD_LEFT);
            $reference = (string) ($payment->payment_number ?? $payment->reference ?? '');

            ApDisbursementBatchItem::query()->create([
                'ap_disbursement_batch_id' => $batch->id,
                'ap_payment_id' => $payment->id,
                'beneficiary_name' => $beneficiaryName,
                'beneficiary_bank_code' => $bankCode,
                'beneficiary_account_number' => $accountNumber,
                'amount' => (string) $payment->total_amount,
                'reference_note' => $reference,
            ]);

            fputcsv($stream, [
                $reference,
                $beneficiaryName,
                $bankCode,
                $accountNumber,
                (string) $payment->total_amount,
                'Pembayaran utang usaha',
            ]);
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        if ($status === ApDisbursementBatch::STATUS_EXPORTED) {
            $filePath = 'banking/disbursements/' . $batchNumber . '.csv';

            Storage::disk(ExportStorage::privateDiskName())->put($filePath, $csv);

            $batch->forceFill([
                'file_path' => $filePath,
                'file_sha256' => hash('sha256', $csv),
            ])->save();
        }
    }

    private function seedPjapConfig(int $companyId, ?int $adminId): void
    {
        PjapConfig::query()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
                'endpoint_url' => 'https://pajak.example.com/api/v1/coretax',
                'api_key_encrypted' => null,
                'webhook_secret_encrypted' => null,
                'is_active' => false,
                'updated_by_user_id' => $adminId,
            ],
        );
    }

    private function activeBankAccountId(): ?int
    {
        $accountId = BankReconciliation::query()
            ->where('status', 'in_progress')
            ->orderByDesc('period_start')
            ->value('account_id');

        if ($accountId !== null) {
            return (int) $accountId;
        }

        $fallback = DB::table('accounts')->where('code', '11110')->value('id');

        return $fallback === null ? null : (int) $fallback;
    }

    private function openBankReconciliation(int $companyId): ?BankReconciliation
    {
        return BankReconciliation::query()
            ->where('status', 'in_progress')
            ->where(function ($query) use ($companyId): void {
                $query->whereNull('branch_id')
                    ->orWhereHas('branch', fn ($branch) => $branch->where('company_id', $companyId));
            })
            ->orderByDesc('period_start')
            ->first();
    }

    /**
     * @return array{incoming: JournalEntryLine|null, outgoing: JournalEntryLine|null}
     */
    private function journalLinesForStatement(int $bankAccountId, Carbon $periodStart, Carbon $periodEnd): array
    {
        $query = fn () => JournalEntryLine::query()
            ->where('account_id', $bankAccountId)
            ->whereHas('journalEntry', fn ($entry) => $entry
                ->where('status', 'posted')
                ->whereBetween('entry_date', [$periodStart->toDateString(), $periodEnd->toDateString()]));

        $incoming = $query()->where('debit', '>', 0)->orderBy('id')->first();
        $outgoing = $query()->where('credit', '>', 0)->orderBy('id')->first();

        if ($incoming !== null && $outgoing !== null) {
            return ['incoming' => $incoming, 'outgoing' => $outgoing];
        }

        $fallback = fn () => JournalEntryLine::query()
            ->where('account_id', $bankAccountId)
            ->whereHas('journalEntry', fn ($entry) => $entry->where('status', 'posted'));

        $incoming ??= $fallback()->where('debit', '>', 0)->orderByDesc('id')->first();
        $outgoing ??= $fallback()->where('credit', '>', 0)->orderByDesc('id')->first();

        return ['incoming' => $incoming, 'outgoing' => $outgoing];
    }

    /**
     * @return Collection<int, ApPayment>
     */
    private function unbatchedConfirmedPayments(int $companyId): Collection
    {
        $batched = ApDisbursementBatchItem::query()
            ->whereHas('batch', fn ($query) => $query->whereIn('status', ApDisbursementBatch::ACTIVE_STATUSES))
            ->pluck('ap_payment_id');

        return ApPayment::query()
            ->where('company_id', $companyId)
            ->where('status', 'confirmed')
            ->where('currency', 'IDR')
            ->whereNotNull('bank_account_id')
            ->whereNotIn('id', $batched)
            ->where('total_amount', '>', 0)
            ->orderBy('id')
            ->get();
    }

    private function checkerUserId(int $makerId): ?int
    {
        $candidate = User::query()
            ->where('email', 'director.finance@example.com')
            ->value('id');

        if ($candidate !== null && (int) $candidate !== $makerId) {
            return (int) $candidate;
        }

        $fallback = User::query()
            ->whereKeyNot($makerId)
            ->orderBy('id')
            ->value('id');

        return $fallback === null ? null : (int) $fallback;
    }
}
