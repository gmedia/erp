<?php

namespace App\Actions\ApOcr;

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillOcrJob;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Membuat draft SupplierBill dari job AP OCR yang sudah selesai (T8A-PR3b, #1650).
 *
 * Jaminan keamanan:
 * - hanya status job `completed` yang boleh diterapkan dan setiap job hanya sekali;
 * - supplier/PO wajib berada di perusahaan (dan cabang) job yang sama;
 * - hasil selalu draft tanpa jurnal GL, tanpa konfirmasi, tanpa status pembayaran;
 * - seluruh total dihitung BCMath dan konsisten dengan konvensi SupplierBillController.
 */
class CreateDraftSupplierBillFromOcrAction
{
    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly DocumentFxSnapshotService $fxSnapshot,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(SupplierBillOcrJob $job, array $data, int $userId, int $companyId): SupplierBill
    {
        return DB::transaction(function () use ($job, $data, $userId, $companyId): SupplierBill {
            $lockedJob = SupplierBillOcrJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ((int) $lockedJob->company_id !== $companyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }

            if ($lockedJob->status !== 'completed') {
                throw ApiErrorException::translated(422, 'ap_ocr.job_not_completed', 'ap_ocr.job_not_completed');
            }

            if (
                $lockedJob->applied_supplier_bill_id !== null
                && SupplierBill::query()->whereKey($lockedJob->applied_supplier_bill_id)->exists()
            ) {
                throw ApiErrorException::translated(422, 'ap_ocr.already_applied', 'ap_ocr.already_applied');
            }

            $payload = is_array($lockedJob->extracted_payload_json) ? $lockedJob->extracted_payload_json : [];
            $supplierId = $this->resolveSupplierId($lockedJob, $data, $companyId);
            $purchaseOrderId = $this->resolvePurchaseOrderId($lockedJob, $payload, $data, $supplierId, $companyId);

            $billDate = $this->resolveBillDate($data, $payload);
            $dueDate = $this->resolveDueDate($data, $payload, $billDate);
            $currency = $this->resolveCurrency($data, $payload);
            $fiscalYear = $this->resolveFiscalYear($billDate);
            $accountId = $this->resolveItemAccountId($billDate->toDateString());
            $lines = $this->buildLines($payload, $accountId);
            $totals = $this->calculateTotals($lines, $payload);
            $billNumber = $this->nextBillNumber();
            $fx = $this->fxSnapshot->invoiceTotals(
                $currency,
                $billDate->toDateString(),
                (int) $lockedJob->branch_id,
                $companyId,
                null,
                $totals['subtotal'],
                $totals['tax_amount'],
                $totals['grand_total'],
            );

            $bill = SupplierBill::query()->create([
                'bill_number' => $billNumber,
                'company_id' => $companyId,
                'supplier_id' => $supplierId,
                'branch_id' => (int) $lockedJob->branch_id,
                'fiscal_year_id' => (int) $fiscalYear->id,
                'purchase_order_id' => $purchaseOrderId,
                'supplier_invoice_number' => $this->nullableString($payload['supplier_invoice_number'] ?? null),
                'supplier_invoice_date' => $this->nullableString($payload['invoice_date'] ?? null),
                'bill_date' => $billDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'currency' => $currency,
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax_amount'],
                'discount_amount' => $totals['discount_amount'],
                'grand_total' => $totals['grand_total'],
                ...$fx,
                'amount_paid' => '0.00',
                'amount_due' => '0.00',
                'status' => 'draft',
                'journal_entry_id' => null,
                'created_by' => $userId,
                'confirmed_by' => null,
                'confirmed_at' => null,
            ]);

            foreach ($lines as $line) {
                $bill->items()->create($line);
            }

            $lockedJob->update(['applied_supplier_bill_id' => $bill->id]);

            return $bill->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveSupplierId(SupplierBillOcrJob $job, array $data, int $companyId): int
    {
        $supplierId = isset($data['supplier_id'])
            ? (int) $data['supplier_id']
            : ($job->matched_supplier_id !== null ? (int) $job->matched_supplier_id : null);

        if ($supplierId === null) {
            throw ApiErrorException::translated(422, 'ap_ocr.supplier_required', 'ap_ocr.supplier_required');
        }

        $supplier = Supplier::query()->find($supplierId);

        if ($supplier === null) {
            throw ValidationException::withMessages([
                'supplier_id' => [__('ap_ocr.supplier_not_found')],
            ]);
        }

        if ((int) $supplier->company_id !== $companyId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $supplierId;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $data
     */
    private function resolvePurchaseOrderId(
        SupplierBillOcrJob $job,
        array $payload,
        array $data,
        int $supplierId,
        int $companyId,
    ): ?int {
        $purchaseOrderId = isset($data['purchase_order_id'])
            ? (int) $data['purchase_order_id']
            : (isset($payload['matched_purchase_order_id']) ? (int) $payload['matched_purchase_order_id'] : null);

        if ($purchaseOrderId === null) {
            return null;
        }

        $purchaseOrder = PurchaseOrder::query()->with('warehouse:id,branch_id')->find($purchaseOrderId);

        if ($purchaseOrder === null) {
            throw ValidationException::withMessages([
                'purchase_order_id' => [__('ap_ocr.purchase_order_not_found')],
            ]);
        }

        if ((int) $purchaseOrder->company_id !== $companyId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        if ((int) $purchaseOrder->warehouse->branch_id !== (int) $job->branch_id) {
            throw new NotFoundHttpException;
        }

        if ((int) $purchaseOrder->supplier_id !== $supplierId) {
            throw ValidationException::withMessages([
                'purchase_order_id' => [__('ap_ocr.purchase_order_mismatch')],
            ]);
        }

        return $purchaseOrderId;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function resolveBillDate(array $data, array $payload): Carbon
    {
        $raw = $data['bill_date'] ?? $payload['invoice_date'] ?? null;

        return is_string($raw) && trim($raw) !== ''
            ? Carbon::parse($raw)->startOfDay()
            : now()->startOfDay();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function resolveDueDate(array $data, array $payload, Carbon $billDate): Carbon
    {
        $raw = $data['due_date'] ?? $payload['due_date'] ?? null;
        $dueDate = is_string($raw) && trim($raw) !== ''
            ? Carbon::parse($raw)->startOfDay()
            : $billDate->copy()->addDays(30);

        if ($dueDate->lt($billDate)) {
            throw ValidationException::withMessages([
                'due_date' => [__('ap_ocr.due_date_before_bill_date')],
            ]);
        }

        return $dueDate;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    private function resolveCurrency(array $data, array $payload): string
    {
        if (isset($data['currency']) && is_string($data['currency'])) {
            return strtoupper(trim($data['currency']));
        }

        $candidate = strtoupper(trim((string) ($payload['currency'] ?? '')));

        if (preg_match('/\A[A-Z]{3}\z/', $candidate) === 1 && $this->isSupportedCurrency($candidate)) {
            return $candidate;
        }

        return Currency::BASE_IDR;
    }

    private function isSupportedCurrency(string $code): bool
    {
        if ($code === Currency::BASE_IDR) {
            return true;
        }

        if (in_array($code, config('app.supported_transaction_currencies', []), true)) {
            return true;
        }

        return Currency::query()->where('code', $code)->where('is_active', true)->exists();
    }

    private function resolveFiscalYear(Carbon $billDate): FiscalYear
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $billDate->toDateString())
            ->where('end_date', '>=', $billDate->toDateString())
            ->where('status', 'open')
            ->first();

        if ($fiscalYear === null) {
            throw ValidationException::withMessages([
                'bill_date' => [__('ap_ocr.fiscal_year_not_found')],
            ]);
        }

        return $fiscalYear;
    }

    private function resolveItemAccountId(string $billDate): int
    {
        try {
            return (int) $this->resolveControlAccount
                ->execute(PostGoodsReceiptJournalAction::INVENTORY_ACCOUNT_CODE, $billDate)
                ->id;
        } catch (ValidationException $exception) {
            $coaVersion = CoaVersion::query()
                ->where('status', 'active')
                ->whereHas('fiscalYear', function ($query) use ($billDate): void {
                    $query->where('start_date', '<=', $billDate)
                        ->where('end_date', '>=', $billDate);
                })
                ->first()
                ?? CoaVersion::query()->where('status', 'active')->orderBy('id')->first();

            if ($coaVersion === null) {
                throw $exception;
            }

            $account = Account::query()
                ->where('coa_version_id', $coaVersion->id)
                ->where('is_active', true)
                ->whereDoesntHave('children')
                ->where('type', 'expense')
                ->orderBy('id')
                ->first()
                ?? Account::query()
                    ->where('coa_version_id', $coaVersion->id)
                    ->where('is_active', true)
                    ->whereDoesntHave('children')
                    ->orderBy('id')
                    ->first();

            if ($account === null) {
                throw $exception;
            }

            return (int) $account->id;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function buildLines(array $payload, int $accountId): array
    {
        $rawItems = is_array($payload['line_items'] ?? null) ? $payload['line_items'] : [];
        $lines = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $description = trim((string) ($item['description'] ?? ''));
            $description = $description !== '' ? $description : 'OCR line item';
            $quantity = $this->normalizeDecimal($item['quantity'] ?? '1');

            if (bccomp($quantity, '0', 4) <= 0) {
                $quantity = '1';
            }

            $unitPrice = $this->normalizeDecimal($item['unit_price'] ?? $item['amount'] ?? '0');

            $lines[] = [
                'account_id' => $accountId,
                'description' => Str::limit($description, 255, ''),
                'quantity' => BcMath::round($quantity, 2),
                'unit_price' => BcMath::round($unitPrice, 2),
                'discount_percent' => '0.00',
                'tax_percent' => '0.00',
                'line_total' => BcMath::round(bcmul($quantity, $unitPrice, 8), 2),
            ];
        }

        if ($lines !== []) {
            return $lines;
        }

        $description = trim((string) ($payload['vendor_name'] ?? $payload['supplier_invoice_number'] ?? ''));
        $unitPrice = $this->normalizeDecimal($payload['subtotal'] ?? $payload['total'] ?? '0');

        return [[
            'account_id' => $accountId,
            'description' => Str::limit($description !== '' ? $description : 'OCR line item', 255, ''),
            'quantity' => '1.00',
            'unit_price' => BcMath::round($unitPrice, 2),
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => BcMath::round($unitPrice, 2),
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $payload
     * @return array{subtotal: string, tax_amount: string, discount_amount: string, grand_total: string}
     */
    private function calculateTotals(array $lines, array $payload): array
    {
        $subtotal = '0.00';

        foreach ($lines as $line) {
            $subtotal = bcadd($subtotal, (string) $line['line_total'], 2);
        }

        $taxAmount = null;

        if (($payload['tax_amount'] ?? null) !== null) {
            $taxAmount = $this->normalizeDecimal($payload['tax_amount']);
        } else {
            $totalRaw = $payload['total'] ?? null;

            if ($totalRaw !== null) {
                $total = $this->normalizeDecimal($totalRaw);
                $difference = bcsub($total, $subtotal, 4);
                $taxAmount = bccomp($difference, '0', 4) > 0 ? BcMath::round($difference, 2) : '0.00';
            }
        }

        $taxAmount = $taxAmount !== null ? BcMath::round($taxAmount, 2) : '0.00';

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'discount_amount' => '0.00',
            'grand_total' => bcadd($subtotal, $taxAmount, 2),
        ];
    }

    private function nextBillNumber(): string
    {
        $yearPrefix = 'BILL-' . now()->format('Y') . '-';
        $lastSequence = SupplierBill::query()
            ->where('bill_number', 'like', $yearPrefix . '%')
            ->pluck('bill_number')
            ->map(static fn (mixed $value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0;

        return $yearPrefix . str_pad((string) ($lastSequence + 1), 6, '0', STR_PAD_LEFT);
    }

    private function normalizeDecimal(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (! is_string($value)) {
            return '0';
        }

        $trimmed = trim($value);

        return preg_match('/\A\d{1,14}(?:\.\d{1,4})?\z/', $trimmed) === 1 ? $trimmed : '0';
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
