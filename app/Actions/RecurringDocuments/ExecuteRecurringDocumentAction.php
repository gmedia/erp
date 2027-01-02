<?php

namespace App\Actions\RecurringDocuments;

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\CustomerInvoices\SyncCustomerInvoiceItemsAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\SupplierBills\SyncSupplierBillItemsAction;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentLine;
use App\Models\RecurringDocumentRun;
use App\Models\SupplierBill;
use App\Models\Unit;
use App\Services\Sales\CustomerInvoiceNumberGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Eksekusi satu jadwal dokumen berulang (#2353).
 *
 * - Baris jadwal dikunci (`lockForUpdate`) dan kunci idempotensi `(dokumen, scheduled_date)`
 *   mencegah dokumen ganda bila scheduler / Run Now dipanggil berulang.
 * - Faktur/tagihan dibuat lewat sinkron item yang sudah ada sehingga snapshot pajak PMK 131/2024
 *   dihitung ulang dari `tax_rule_id` saat tanggal jadwal (bukan disalin dari template).
 * - Mode `auto_post` memanggil action posting yang ada; kegagalan (periode ditutup, akun kontrol
 *   hilang, dll.) membatalkan seluruh dokumen di savepoint, mencatat run `failed`, dan tidak
 *   memajukan `next_run_date`.
 */
class ExecuteRecurringDocumentAction
{
    public function __construct(
        private readonly SyncCustomerInvoiceItemsAction $syncCustomerInvoiceItems,
        private readonly PostCustomerInvoiceJournalAction $postCustomerInvoiceJournal,
        private readonly CustomerInvoiceNumberGenerator $invoiceNumbers,
        private readonly SyncSupplierBillItemsAction $syncSupplierBillItems,
        private readonly PostSupplierBillJournalAction $postSupplierBillJournal,
        private readonly GenerateDefaultDocumentNumberAction $documentNumbers,
        private readonly AssertPeriodOpenForPostingAction $periodOpen,
    ) {}

    public static function idempotencyKey(int $recurringDocumentId, string $scheduledDate): string
    {
        return "recurring_document:{$recurringDocumentId}:{$scheduledDate}";
    }

    public function execute(RecurringDocument $document, ?int $userId = null, bool $oncePerDay = false): RecurringDocumentRun
    {
        $failureContext = null;

        try {
            return DB::transaction(function () use ($document, $userId, $oncePerDay, &$failureContext): RecurringDocumentRun {
                /** @var RecurringDocument $locked */
                $locked = RecurringDocument::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

                if ($locked->status !== RecurringDocument::STATUS_ACTIVE) {
                    throw ApiErrorException::translated(
                        422,
                        'recurring_document.not_active',
                        'recurring_document.not_active',
                    );
                }

                if ($oncePerDay) {
                    $todayRun = RecurringDocumentRun::query()
                        ->where('recurring_document_id', $locked->id)
                        ->whereDate('executed_at', now()->toDateString())
                        ->whereIn('status', [RecurringDocumentRun::STATUS_GENERATED, RecurringDocumentRun::STATUS_POSTED])
                        ->orderByDesc('id')
                        ->first();

                    if ($todayRun !== null) {
                        return $todayRun;
                    }
                }

                $scheduledDate = $locked->next_run_date->toDateString();
                $idempotencyKey = self::idempotencyKey((int) $locked->id, $scheduledDate);

                /** @var RecurringDocumentRun|null $existing */
                $existing = $this->findRunForDate((int) $locked->id, $scheduledDate, true);

                if ($existing !== null && $this->isSuccessfulRun($existing)) {
                    return $existing;
                }

                if ($this->scheduleExhausted($locked)) {
                    $locked->update([
                        'status' => RecurringDocument::STATUS_COMPLETED,
                        'updated_by' => $userId,
                    ]);

                    return $this->recordSkipped($locked, $scheduledDate, $idempotencyKey, $userId, $existing);
                }

                $failureContext = [
                    'document_id' => (int) $locked->id,
                    'company_id' => (int) $locked->company_id,
                    'scheduled_date' => $scheduledDate,
                    'idempotency_key' => $idempotencyKey,
                ];

                $fiscalYear = $this->resolveFiscalYear($scheduledDate);

                if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
                    throw ValidationException::withMessages([
                        'scheduled_date' => __('recurring_document.fiscal_year_unavailable', ['date' => $scheduledDate]),
                    ]);
                }

                $this->periodOpen->execute(
                    (int) $fiscalYear->id,
                    $scheduledDate,
                    (int) $locked->company_id,
                    (int) $locked->branch_id,
                );

                return DB::transaction(function () use ($locked, $fiscalYear, $scheduledDate, $idempotencyKey, $userId, $existing): RecurringDocumentRun {
                    $locked->load('lines');

                    if ($locked->lines->isEmpty()) {
                        throw ValidationException::withMessages([
                            'lines' => __('recurring_document.lines_required'),
                        ]);
                    }

                    if ($locked->lines->contains(static fn (RecurringDocumentLine $line): bool => $line->account_id === null)) {
                        throw ValidationException::withMessages([
                            'lines' => __('recurring_document.account_required'),
                        ]);
                    }

                    $this->assertLineUnitsBelongToCompany($locked);

                    [$documentId, $runStatus] = $locked->isCustomerInvoice()
                        ? $this->generateCustomerInvoice($locked, $fiscalYear, $scheduledDate, $userId)
                        : $this->generateSupplierBill($locked, $fiscalYear, $scheduledDate, $userId);

                    $nextRunDate = $locked->computeNextRunDate(CarbonImmutable::parse($scheduledDate))->toDateString();
                    $runCount = (int) $locked->run_count + 1;
                    $completed = ($locked->max_occurrences !== null && $runCount >= (int) $locked->max_occurrences)
                        || ($locked->end_date !== null && $nextRunDate > $locked->end_date->toDateString());

                    $locked->update([
                        'next_run_date' => $nextRunDate,
                        'last_run_at' => now(),
                        'run_count' => $runCount,
                        'status' => $completed ? RecurringDocument::STATUS_COMPLETED : $locked->status,
                        'updated_by' => $userId,
                    ]);

                    $run = $this->runForSave($existing, $idempotencyKey);
                    $run->fill([
                        'recurring_document_id' => $locked->id,
                        'company_id' => $locked->company_id,
                        'scheduled_date' => $scheduledDate,
                        'status' => $runStatus,
                        'customer_invoice_id' => $locked->isCustomerInvoice() ? $documentId : null,
                        'supplier_bill_id' => $locked->isSupplierBill() ? $documentId : null,
                        'idempotency_key' => $idempotencyKey,
                        'error_message' => null,
                        'executed_by' => $userId,
                        'executed_at' => now(),
                    ])->save();

                    return $run;
                });
            });
        } catch (Throwable $exception) {
            if ($failureContext === null) {
                throw $exception;
            }

            $failed = $this->recordFailure($failureContext, $userId, $exception);

            if ($this->isSuccessfulRun($failed)) {
                return $failed;
            }

            throw ApiErrorException::translated(
                422,
                'recurring_document.generation_failed',
                'recurring_document.generation_failed',
            )->withMeta(['run_ulid' => $failed->ulid]);
        }
    }

    /**
     * Catat kegagalan tanpa menimpa run yang sudah sukses (generated/posted) akibat eksekusi paralel.
     *
     * @param  array{document_id: int, company_id: int, scheduled_date: string, idempotency_key: string}  $context
     */
    private function recordFailure(array $context, ?int $userId, Throwable $exception): RecurringDocumentRun
    {
        try {
            return $this->persistFailure($context, $userId, $exception);
        } catch (QueryException $duplicate) {
            if (! $this->isDuplicateKeyException($duplicate)) {
                throw $duplicate;
            }

            try {
                return $this->persistFailure($context, $userId, $exception);
            } catch (QueryException $retryDuplicate) {
                if (! $this->isDuplicateKeyException($retryDuplicate)) {
                    throw $retryDuplicate;
                }

                $winner = DB::transaction(
                    fn (): ?RecurringDocumentRun => $this->findRunForDate(
                        $context['document_id'],
                        $context['scheduled_date'],
                        true,
                    ),
                );

                if ($winner !== null) {
                    return $winner;
                }

                throw $retryDuplicate;
            }
        }
    }

    private function isDuplicateKeyException(QueryException $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            || ((string) $exception->getCode() === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062);
    }

    /**
     * @param  array{document_id: int, company_id: int, scheduled_date: string, idempotency_key: string}  $context
     */
    private function persistFailure(array $context, ?int $userId, Throwable $exception): RecurringDocumentRun
    {
        return DB::transaction(function () use ($context, $userId, $exception): RecurringDocumentRun {
            RecurringDocument::query()->whereKey($context['document_id'])->lockForUpdate()->first();

            $existing = $this->findRunForDate($context['document_id'], $context['scheduled_date'], true);

            if ($existing !== null && $this->isSuccessfulRun($existing)) {
                return $existing;
            }

            $run = $this->runForSave($existing, $context['idempotency_key']);
            $run->fill([
                'recurring_document_id' => $context['document_id'],
                'company_id' => $context['company_id'],
                'scheduled_date' => $context['scheduled_date'],
                'status' => RecurringDocumentRun::STATUS_FAILED,
                'customer_invoice_id' => null,
                'supplier_bill_id' => null,
                'idempotency_key' => $context['idempotency_key'],
                'error_message' => $this->safeMessage($exception),
                'executed_by' => $userId,
                'executed_at' => now(),
            ])->save();

            return $run;
        });
    }

    private function findRunForDate(int $documentId, string $scheduledDate, bool $lock = false): ?RecurringDocumentRun
    {
        $query = RecurringDocumentRun::query()
            ->where('recurring_document_id', $documentId)
            ->where('scheduled_date', $scheduledDate);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function isSuccessfulRun(RecurringDocumentRun $run): bool
    {
        return in_array($run->status, [RecurringDocumentRun::STATUS_GENERATED, RecurringDocumentRun::STATUS_POSTED], true);
    }

    private function assertLineUnitsBelongToCompany(RecurringDocument $document): void
    {
        $unitIds = $document->lines
            ->pluck('unit_id')
            ->filter(static fn (mixed $unitId): bool => $unitId !== null)
            ->map(static fn (mixed $unitId): int => (int) $unitId)
            ->unique()
            ->values();

        if ($unitIds->isEmpty()) {
            return;
        }

        $hasForeignUnit = Unit::query()
            ->whereKey($unitIds->all())
            ->whereNotNull('company_id')
            ->where('company_id', '!=', (int) $document->company_id)
            ->exists();

        if ($hasForeignUnit) {
            throw ValidationException::withMessages([
                'lines' => __('recurring_document.unit_company_invalid'),
            ]);
        }
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function generateCustomerInvoice(
        RecurringDocument $document,
        FiscalYear $fiscalYear,
        string $scheduledDate,
        ?int $userId,
    ): array {
        if ($document->customer_id === null) {
            throw ValidationException::withMessages([
                'customer_id' => __('recurring_document.customer_required'),
            ]);
        }

        $date = Carbon::parse($scheduledDate);
        $days = (int) $document->payment_term_days;

        $invoice = CustomerInvoice::query()->create([
            'invoice_number' => $this->invoiceNumbers->next((int) $document->company_id, $date),
            'company_id' => (int) $document->company_id,
            'customer_id' => (int) $document->customer_id,
            'branch_id' => (int) $document->branch_id,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'invoice_date' => $scheduledDate,
            'due_date' => $date->copy()->addDays($days)->toDateString(),
            'payment_terms' => "Net {$days}",
            'currency' => strtoupper((string) ($document->currency ?: 'IDR')),
            'exchange_rate' => $document->exchange_rate !== null ? (string) $document->exchange_rate : '1.000000',
            'subtotal' => '0.00',
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => '0.00',
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'amount_due' => '0.00',
            'status' => 'draft',
            'notes' => $document->notes,
            'created_by' => $userId,
        ]);

        $items = $document->lines->map(fn (RecurringDocumentLine $line): array => $this->linePayload($line))->all();
        $this->syncCustomerInvoiceItems->execute($invoice, $items);
        $invoice->refresh();

        if ($document->generation_mode !== RecurringDocument::MODE_AUTO_POST) {
            return [(int) $invoice->id, RecurringDocumentRun::STATUS_GENERATED];
        }

        $invoice->forceFill([
            'status' => 'sent',
            'sent_by' => $userId,
            'sent_at' => now(),
            'amount_due' => $invoice->outstandingAmountDue(),
        ])->save();

        $journal = $this->postCustomerInvoiceJournal->execute($invoice->refresh());

        if ($journal === null) {
            throw ValidationException::withMessages([
                'status' => __('recurring_document.generation_failed'),
            ]);
        }

        return [(int) $invoice->id, RecurringDocumentRun::STATUS_POSTED];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function generateSupplierBill(
        RecurringDocument $document,
        FiscalYear $fiscalYear,
        string $scheduledDate,
        ?int $userId,
    ): array {
        if ($document->supplier_id === null) {
            throw ValidationException::withMessages([
                'supplier_id' => __('recurring_document.supplier_required'),
            ]);
        }

        $date = Carbon::parse($scheduledDate);
        $days = (int) $document->payment_term_days;

        $billNumber = $this->documentNumbers->execute(
            documentType: 'supplier_bill',
            prefix: 'BILL',
            branchId: (int) $document->branch_id,
            date: $date,
            companyId: (int) $document->company_id,
            existingModel: SupplierBill::class,
            numberColumn: 'bill_number',
        );

        $bill = SupplierBill::query()->create([
            'bill_number' => $billNumber,
            'company_id' => (int) $document->company_id,
            'supplier_id' => (int) $document->supplier_id,
            'branch_id' => (int) $document->branch_id,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'supplier_invoice_number' => null,
            'supplier_invoice_date' => null,
            'bill_date' => $scheduledDate,
            'due_date' => $date->copy()->addDays($days)->toDateString(),
            'payment_terms' => "Net {$days}",
            'currency' => strtoupper((string) ($document->currency ?: 'IDR')),
            'exchange_rate' => $document->exchange_rate !== null ? (string) $document->exchange_rate : '1.000000',
            'subtotal' => '0.00',
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => '0.00',
            'amount_paid' => '0.00',
            'withholding_tax_amount' => '0.00',
            'amount_due' => '0.00',
            'status' => 'draft',
            'is_opening_balance' => false,
            'notes' => $document->notes,
            'created_by' => $userId,
        ]);

        $items = $document->lines->map(fn (RecurringDocumentLine $line): array => $this->linePayload($line))->all();
        $this->syncSupplierBillItems->execute($bill, $items);
        $bill->refresh();

        if ($document->generation_mode !== RecurringDocument::MODE_AUTO_POST) {
            return [(int) $bill->id, RecurringDocumentRun::STATUS_GENERATED];
        }

        $bill->forceFill([
            'status' => 'confirmed',
            'confirmed_by' => $userId,
            'confirmed_at' => now(),
            'amount_due' => $this->supplierBillOutstanding($bill),
        ])->save();

        $journal = $this->postSupplierBillJournal->execute($bill->refresh());

        if ($journal === null) {
            throw ValidationException::withMessages([
                'status' => __('recurring_document.generation_failed'),
            ]);
        }

        return [(int) $bill->id, RecurringDocumentRun::STATUS_POSTED];
    }

    /**
     * @return array<string, mixed>
     */
    private function linePayload(RecurringDocumentLine $line): array
    {
        return [
            'product_id' => $line->product_id,
            'account_id' => $line->account_id,
            'unit_id' => $line->unit_id,
            'description' => $line->description,
            'quantity' => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            'discount_percent' => (string) $line->discount_percent,
            'tax_rule_id' => $line->tax_rule_id,
            'tax_percent' => (string) $line->tax_percent,
            'notes' => $line->notes,
        ];
    }

    private function scheduleExhausted(RecurringDocument $document): bool
    {
        if ($document->max_occurrences !== null && (int) $document->run_count >= (int) $document->max_occurrences) {
            return true;
        }

        return $document->end_date !== null
            && $document->next_run_date->toDateString() > $document->end_date->toDateString();
    }

    private function resolveFiscalYear(string $date): ?FiscalYear
    {
        return FiscalYear::query()
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->orderByDesc('start_date')
            ->first();
    }

    private function runForSave(?RecurringDocumentRun $existing, string $idempotencyKey): RecurringDocumentRun
    {
        if ($existing !== null) {
            $fresh = RecurringDocumentRun::query()->whereKey($existing->getKey())->lockForUpdate()->first();

            if ($fresh !== null) {
                return $fresh;
            }
        }

        return new RecurringDocumentRun(['idempotency_key' => $idempotencyKey]);
    }

    private function recordSkipped(
        RecurringDocument $document,
        string $scheduledDate,
        string $idempotencyKey,
        ?int $userId,
        ?RecurringDocumentRun $existing,
    ): RecurringDocumentRun {
        $run = $this->runForSave($existing, $idempotencyKey);
        $run->fill([
            'recurring_document_id' => $document->id,
            'company_id' => $document->company_id,
            'scheduled_date' => $scheduledDate,
            'status' => RecurringDocumentRun::STATUS_SKIPPED,
            'customer_invoice_id' => null,
            'supplier_bill_id' => null,
            'idempotency_key' => $idempotencyKey,
            'error_message' => __('recurring_document.schedule_completed'),
            'executed_by' => $userId,
            'executed_at' => now(),
        ])->save();

        return $run;
    }

    private function safeMessage(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            $message = (string) collect($exception->errors())->flatten()->first();
        } elseif ($exception instanceof ApiErrorException) {
            $message = $exception->getMessage();
        } else {
            $message = __('recurring_document.generation_failed');
        }

        return mb_substr($message !== '' ? $message : __('recurring_document.generation_failed'), 0, 1000);
    }

    private function supplierBillOutstanding(SupplierBill $bill): string
    {
        $paid = bcadd(
            (string) ($bill->amount_paid ?? '0'),
            (string) ($bill->withholding_tax_amount ?? '0'),
            2,
        );
        $due = bcsub((string) $bill->grand_total, $paid, 2);

        return bccomp($due, '0', 2) < 0 ? '0.00' : $due;
    }
}
