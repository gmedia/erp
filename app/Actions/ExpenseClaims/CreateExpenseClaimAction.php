<?php

namespace App\Actions\ExpenseClaims;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\CashAdvance;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Projects\ProjectCostTagGuard;
use App\Support\Treasury\EmployeeBranchScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Buat klaim beban berstatus draft (T3B-PR2, #1049). Nomor `EXP-YYYY-000001`.
 *
 * Validasi per baris dijalankan di sini (fail-closed, di dalam transaksi):
 * - requires_receipt -> wajib token kwitansi (422 treasury.receipt_required);
 * - max_amount_per_claim -> nilai baris tidak boleh melebihi batas kategori (422 treasury.amount_exceeds_category_limit);
 * - kwitansi dipromosikan lewat PromoteChunkedUploadAction di dalam transaksi bisnis.
 *
 * Bila cash_advance_id terisi: uang muka dikunci dan harus cocok mata uang, karyawan, cabang, serta
 * berstatus disbursed/partially_settled.
 */
class CreateExpenseClaimAction
{
    public const DOCUMENT_TYPE = 'expense_claim';

    public const DOCUMENT_PREFIX = 'EXP';

    private const SCALE = 2;

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly PromoteChunkedUploadAction $promoteUpload,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): ExpenseClaim
    {
        return TransactionRetrier::run(function () use ($validated): ExpenseClaim {
            $employment = EmployeeBranchScope::currentEmploymentOrFail((int) $validated['employee_id']);
            $date = Carbon::parse((string) $validated['claim_date']);
            $currency = strtoupper((string) ($validated['currency'] ?? 'IDR'));
            $companyId = EmployeeBranchScope::companyIdOf($employment);

            $advance = $this->lockAdvanceOrNull($validated, $currency, (int) $employment->employee_id, (int) $employment->branch_id);

            $rate = $this->fx->resolveCommercialRate(
                $currency,
                $date,
                (int) $employment->branch_id,
                $companyId,
                isset($validated['exchange_rate']) ? (string) $validated['exchange_rate'] : null,
            );

            // B6: normalisasi sekali; payload `lines: {"1": {...}}` (sparse) tidak boleh memicu Undefined array key.
            $rawLines = array_values($validated['lines'] ?? []);

            // T4C-PR3a (#1105): tag proyek per baris (opsional), satu perusahaan dengan klaim.
            ProjectCostTagGuard::assertLines($rawLines, $companyId, 'lines', (int) $employment->branch_id);
            $lines = $this->buildLines($rawLines, $rate);
            $total = $this->sum($lines);

            $claim = ExpenseClaim::query()->create([
                'claim_number' => $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    prefix: self::DOCUMENT_PREFIX,
                    branchId: (int) $employment->branch_id,
                    date: $date,
                    companyId: $companyId,
                    existingModel: ExpenseClaim::class,
                    numberColumn: 'claim_number',
                ),
                'employee_id' => (int) $employment->employee_id,
                'cash_advance_id' => $advance?->id,
                'branch_id' => (int) $employment->branch_id,
                'company_id' => $companyId,
                'department_id' => $validated['department_id'] ?? null,
                'claim_date' => $date->toDateString(),
                'currency' => $currency,
                'exchange_rate' => $rate,
                'total_amount' => $total,
                'base_total_amount' => $advance === null
                    ? $this->sumBase($lines)
                    : $this->fx->toBaseAmount($total, $rate),
                'notes' => $validated['notes'] ?? null,
                'status' => ExpenseClaim::STATUS_DRAFT,
                'created_by' => Auth::id(),
            ]);

            $claim->lines()->createMany($this->linesWithReceipts($lines, $rawLines, $rate));

            return $claim->refresh()->load(ExpenseClaim::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Uang muka dikunci bila dipakai. Mata uang, karyawan, cabang, dan status harus cocok.
     *
     * @param  array<string, mixed>  $validated
     */
    private function lockAdvanceOrNull(array $validated, string $currency, int $employeeId, int $branchId): ?CashAdvance
    {
        if (! isset($validated['cash_advance_id'])) {
            return null;
        }

        /** @var CashAdvance $advance */
        $advance = CashAdvance::query()->lockForUpdate()->findOrFail((int) $validated['cash_advance_id']);

        if ((int) $advance->employee_id !== $employeeId) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_employee_mismatch', 'treasury.cash_advance_employee_mismatch');
        }

        if ((int) $advance->branch_id !== $branchId) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_branch_mismatch', 'treasury.cash_advance_branch_mismatch');
        }

        if ($advance->currency !== $currency) {
            throw ApiErrorException::translated(422, 'treasury.currency_mismatch', 'treasury.currency_mismatch');
        }

        if (! in_array($advance->status, CashAdvance::SETTLABLE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'treasury.cash_advance_not_settlable', 'treasury.cash_advance_not_settlable');
        }

        return $advance;
    }

    /**
     * Hitung nilai tiap baris (BCMath, IDR dasar lewat DocumentFxCalculator) dan tegakkan batas kategori.
     *
     * @param  array<int, array<string, mixed>>  $rawLines
     * @return list<array{category: ExpenseCategory, amount: string, base: string}>
     */
    private function buildLines(array $rawLines, string $rate): array
    {
        $lines = [];

        foreach ($rawLines as $index => $line) {
            /** @var ExpenseCategory $category */
            $category = ExpenseCategory::query()->whereKey((int) $line['expense_category_id'])->firstOrFail();
            $amount = (string) $line['amount'];

            if ($category->max_amount_per_claim !== null && bccomp($amount, (string) $category->max_amount_per_claim, self::SCALE) > 0) {
                throw ApiErrorException::translated(422, 'treasury.amount_exceeds_category_limit', 'treasury.amount_exceeds_category_limit');
            }

            $hasReceipt = isset($line['receipt_upload_id']) && $line['receipt_upload_id'] !== '';

            if ($category->requires_receipt && ! $hasReceipt) {
                throw ApiErrorException::translated(422, 'treasury.receipt_required', 'treasury.receipt_required');
            }

            $lines[$index] = [
                'category' => $category,
                'amount' => $amount,
                'base' => $this->fx->toBaseAmount($amount, $rate),
            ];
        }

        return array_values($lines);
    }

    /**
     * Susun payload baris dan promosikan kwitansi di dalam transaksi bisnis.
     *
     * @param  list<array{category: ExpenseCategory, amount: string, base: string}>  $lines
     * @param  array<int, array<string, mixed>>  $rawLines
     * @return list<array<string, mixed>>
     */
    private function linesWithReceipts(array $lines, array $rawLines, string $rate): array
    {
        $payload = [];

        foreach ($lines as $index => $line) {
            $raw = $rawLines[$index];
            $receiptToken = $raw['receipt_upload_id'] ?? null;

            $payload[] = [
                'expense_category_id' => $line['category']->id,
                'department_id' => $raw['department_id'] ?? null,
                'project_id' => $raw['project_id'] ?? null,
                'project_task_id' => ($raw['project_id'] ?? null) !== null ? ($raw['project_task_id'] ?? null) : null,
                'expense_date' => (string) $raw['expense_date'],
                'description' => (string) $raw['description'],
                'amount' => $line['amount'],
                'base_amount' => $line['base'],
                'receipt_path' => $receiptToken !== null && $receiptToken !== ''
                    ? $this->promoteUpload->execute((string) $receiptToken, 'expense_receipt')
                    : null,
            ];
        }

        return $payload;
    }

    /**
     * Jumlah BCMath eksak dari base per baris (klaim standalone): identik dengan jurnal accrual/pembayaran (B9).
     *
     * @param  list<array{category: ExpenseCategory, amount: string, base: string}>  $lines
     */
    private function sumBase(array $lines): string
    {
        $total = '0.00';

        foreach ($lines as $line) {
            $total = bcadd($total, $line['base'], self::SCALE);
        }

        return $total;
    }

    /**
     * @param  list<array{category: ExpenseCategory, amount: string, base: string}>  $lines
     */
    private function sum(array $lines): string
    {
        $total = '0.00';

        foreach ($lines as $line) {
            $total = bcadd($total, $line['amount'], self::SCALE);
        }

        return $total;
    }
}
