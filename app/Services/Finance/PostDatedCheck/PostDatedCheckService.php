<?php

namespace App\Services\Finance\PostDatedCheck;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsRealizedFxSettlement;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\PostDatedCheck;
use App\Models\PostDatedCheckAllocation;
use App\Models\PostDatedCheckJournal;
use App\Models\SupplierBill;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mesin subledger Giro Mundur / Post-Dated Check 3 tahap (T7B1-PR4, #1585).
 *
 * - Tahap 1 (terima/terbit): reklasifikasi AR/AP ke akun non-kas 11150/21170 dengan jurnal
 *   statutori; sisa faktur/tagihan dikurangi dan selisih kurs historis direalisasi (bila valas).
 * - Tahap 1b (setor kliring): tanda terima giro AR disetor ke bank; tanpa jurnal GL.
 * - Tahap 2 (cair): 11150/21170 berpindah ke akun bank (arus kas PSAK 2 baru timbul di sini).
 * - Tahap 3 (tolak): jurnal pembalik atas jurnal tahap 1 (jurnal asli TIDAK dihapus) dan
 *   pemulihan sisa faktur/tagihan; status dokumen kembali overdue bila sudah lewat jatuh tempo.
 *
 * Semua tautan GL disimpan di `post_dated_check_journals` per tahap dan buku (`book_code`).
 */
class PostDatedCheckService
{
    use ConvertsJournalLinesToBaseCurrency;
    use PostsRealizedFxSettlement;

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * Tahap 1 — terima giro pelanggan (AR) atau terbitkan giro pemasok (AP).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, int $companyId, int $branchId, ?int $actorId = null): PostDatedCheck
    {
        return DB::transaction(function () use ($data, $companyId, $branchId, $actorId): PostDatedCheck {
            $direction = (string) ($data['direction'] ?? '');
            $this->assertDirection($direction);
            $this->assertBranchInCompany($branchId, $companyId);

            $customerId = $direction === PostDatedCheck::DIRECTION_RECEIVABLE
                ? $this->nullableInt($data['customer_id'] ?? null)
                : null;
            $supplierId = $direction === PostDatedCheck::DIRECTION_PAYABLE
                ? $this->nullableInt($data['supplier_id'] ?? null)
                : null;

            if ($direction === PostDatedCheck::DIRECTION_RECEIVABLE && $this->nullableInt($data['supplier_id'] ?? null) !== null) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if ($direction === PostDatedCheck::DIRECTION_PAYABLE && $this->nullableInt($data['customer_id'] ?? null) !== null) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if ($direction === PostDatedCheck::DIRECTION_RECEIVABLE && $customerId === null) {
                throw ValidationException::withMessages([
                    'customer_id' => __('post_dated_check.customer_required'),
                ]);
            }

            if ($direction === PostDatedCheck::DIRECTION_PAYABLE && $supplierId === null) {
                throw ValidationException::withMessages([
                    'supplier_id' => __('post_dated_check.supplier_required'),
                ]);
            }

            $issueDate = Carbon::parse((string) ($data['issue_date'] ?? ''))->toDateString();
            $maturityDate = Carbon::parse((string) ($data['maturity_date'] ?? ''))->toDateString();

            if (strcmp($maturityDate, $issueDate) < 0) {
                throw ApiErrorException::translated(422, 'post_dated_check.invalid_dates', 'post_dated_check.invalid_dates');
            }

            $amount = $this->normalizeMoney($data['amount'] ?? null, 'amount');

            if (bccomp($amount, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('post_dated_check.amount_invalid'),
                ]);
            }

            $currency = strtoupper(trim((string) ($data['currency_code'] ?? Currency::BASE_IDR)));
            $currency = $currency === '' ? Currency::BASE_IDR : $currency;
            $functional = DocumentFxCalculator::functionalCurrencyFor($companyId);
            $explicitRate = array_key_exists('exchange_rate', $data) && $data['exchange_rate'] !== null && $data['exchange_rate'] !== ''
                ? (string) $data['exchange_rate']
                : null;
            $rate = $this->fx->resolveCommercialRate(
                $currency,
                $issueDate,
                $branchId,
                $companyId,
                $explicitRate,
                $functional,
            );
            $isForeign = $this->isForeignCurrency($currency, $functional);

            $allocations = $this->normalizeAllocations($data['allocations'] ?? [], $direction);
            $documents = $this->loadAllocationDocuments($direction, array_keys($allocations));
            $this->assertAllocationsEligible(
                $direction,
                $allocations,
                $documents,
                $companyId,
                $branchId,
                $customerId,
                $supplierId,
                $currency,
                $amount,
            );

            $baseAmount = '0.00';
            $docBaseTotal = '0.00';
            $realizedTotal = '0.00';
            $allocationRows = [];

            foreach ($allocations as $documentId => $allocatedAmount) {
                /** @var CustomerInvoice|SupplierBill|null $document */
                $document = $documents->get($documentId);

                if ($document === null) {
                    throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
                }

                $allocatedBase = $this->fx->toBaseAmount($allocatedAmount, $rate);
                $baseAmount = bcadd($baseAmount, $allocatedBase, 2);

                if ($isForeign) {
                    $docRate = DocumentFxCalculator::validatedRateOrFail(
                        (string) $document->exchange_rate,
                        strtoupper((string) $document->currency),
                        $issueDate,
                    );
                    $parts = $this->realizedFxForAllocation(
                        $allocatedAmount,
                        $docRate,
                        $rate,
                        isAr: $direction === PostDatedCheck::DIRECTION_RECEIVABLE,
                    );
                    $docBaseTotal = bcadd($docBaseTotal, $parts['doc_base'], 2);
                    $realizedTotal = bcadd($realizedTotal, $parts['realized'], 2);
                }

                $allocationRows[] = [
                    'document' => $document,
                    'allocated_amount' => $allocatedAmount,
                    'allocated_base_amount' => $allocatedBase,
                ];
            }

            if (! $isForeign) {
                $docBaseTotal = $baseAmount;
            }

            $documentNumber = $this->generateDocumentNumber($companyId, $direction, $issueDate);
            $check = PostDatedCheck::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'document_number' => $documentNumber,
                'direction' => $direction,
                'check_number' => trim((string) ($data['check_number'] ?? '')),
                'issuer_bank_name' => trim((string) ($data['issuer_bank_name'] ?? '')),
                'bank_account_id' => $this->nullableInt($data['bank_account_id'] ?? null),
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'issue_date' => $issueDate,
                'maturity_date' => $maturityDate,
                'currency_code' => $currency,
                'exchange_rate' => $rate,
                'amount' => $amount,
                'base_amount' => $baseAmount,
                'status' => PostDatedCheck::STATUS_RECEIVED,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actorId,
            ]);

            foreach ($allocationRows as $row) {
                /** @var CustomerInvoice|SupplierBill $document */
                $document = $row['document'];

                PostDatedCheckAllocation::query()->create([
                    'post_dated_check_id' => $check->id,
                    'customer_invoice_id' => $document instanceof CustomerInvoice ? $document->id : null,
                    'supplier_bill_id' => $document instanceof SupplierBill ? $document->id : null,
                    'allocated_amount' => $row['allocated_amount'],
                    'allocated_base_amount' => $row['allocated_base_amount'],
                ]);
            }

            $giroAccount = $this->resolveGiroAccount($direction, $issueDate);
            $controlAccount = $this->resolveControlAccount->execute(
                $direction === PostDatedCheck::DIRECTION_RECEIVABLE ? '11200' : '21100',
                $issueDate,
            );
            $memo = "Post-Dated Check {$documentNumber}";
            $lines = $this->buildStageOneLines(
                $direction,
                $isForeign,
                (int) $giroAccount->id,
                (int) $controlAccount->id,
                $branchId,
                $baseAmount,
                $docBaseTotal,
                $realizedTotal,
                $issueDate,
                $documentNumber,
                $memo,
            );

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $issueDate,
                'reference' => $documentNumber,
                'description' => "Post-Dated Check {$documentNumber}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PostDatedCheck::class,
                'source_id' => $check->id,
                'branch_id' => $branchId,
                'company_id' => $companyId,
                'lines' => $lines,
            ]);

            PostDatedCheckJournal::query()->create([
                'post_dated_check_id' => $check->id,
                'stage' => PostDatedCheckJournal::STAGE_RECEIVED,
                'book_code' => PostDatedCheckJournal::BOOK_STATUTORY,
                'journal_entry_id' => $journal->id,
            ]);

            foreach ($allocationRows as $row) {
                /** @var CustomerInvoice|SupplierBill $document */
                $document = $row['document'];
                $allocatedAmount = $row['allocated_amount'];

                if ($document instanceof CustomerInvoice) {
                    $document->forceFill([
                        'amount_received' => bcadd((string) $document->amount_received, $allocatedAmount, 2),
                        'amount_due' => bcsub((string) $document->amount_due, $allocatedAmount, 2),
                    ])->save();
                    $document->updatePaymentStatus();
                } else {
                    $document->forceFill([
                        'amount_paid' => bcadd((string) $document->amount_paid, $allocatedAmount, 2),
                        'amount_due' => bcsub((string) $document->amount_due, $allocatedAmount, 2),
                    ])->save();
                    $document->updatePaymentStatus();
                }
            }

            return $this->loadForResponse($check->fresh());
        });
    }

    /**
     * Tahap 1b — setor giro pelanggan (AR) ke bank untuk kliring. Tanpa jurnal GL.
     *
     * @param  array<string, mixed>  $data
     */
    public function deposit(PostDatedCheck $postDatedCheck, array $data): PostDatedCheck
    {
        return DB::transaction(function () use ($postDatedCheck, $data): PostDatedCheck {
            $locked = PostDatedCheck::query()->whereKey($postDatedCheck->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->direction !== PostDatedCheck::DIRECTION_RECEIVABLE
                || $locked->status !== PostDatedCheck::STATUS_RECEIVED) {
                throw ApiErrorException::translated(422, 'post_dated_check.invalid_status', 'post_dated_check.invalid_status');
            }

            $depositedAt = Carbon::parse((string) ($data['deposited_at'] ?? ''))->toDateString();
            $bankAccountId = $this->resolveBankAccountId($locked, $data);

            $locked->update([
                'status' => PostDatedCheck::STATUS_DEPOSITED,
                'deposited_at' => $depositedAt,
                'bank_account_id' => $bankAccountId,
            ]);

            return $this->loadForResponse($locked->fresh());
        });
    }

    /**
     * Tahap 2 — giro cair: 11150/21170 berpindah ke akun bank pada tanggal cair.
     *
     * @param  array<string, mixed>  $data
     */
    public function clear(PostDatedCheck $postDatedCheck, array $data): PostDatedCheck
    {
        return DB::transaction(function () use ($postDatedCheck, $data): PostDatedCheck {
            $locked = PostDatedCheck::query()->whereKey($postDatedCheck->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [PostDatedCheck::STATUS_RECEIVED, PostDatedCheck::STATUS_DEPOSITED], true)) {
                throw ApiErrorException::translated(422, 'post_dated_check.invalid_status', 'post_dated_check.invalid_status');
            }

            $clearedDate = Carbon::parse((string) ($data['cleared_date'] ?? ''))->toDateString();
            $bankAccountId = $this->resolveBankAccountId($locked, $data);
            $bankAccount = Account::query()->find($bankAccountId);
            $resolvedBank = $bankAccount !== null
                ? $this->resolveControlAccount->resolveLeafCounterpart($bankAccount, $clearedDate)
                : null;

            if ($resolvedBank === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.bank_account_invalid', 'post_dated_check.bank_account_invalid');
            }

            $giroAccount = $this->resolveGiroAccount($locked->direction, $clearedDate);
            $baseAmount = bcadd((string) $locked->base_amount, '0', 2);
            $memo = "Post-Dated Check Clear {$locked->document_number}";
            $branchId = (int) $locked->branch_id;

            $lines = $locked->direction === PostDatedCheck::DIRECTION_RECEIVABLE
                ? [
                    $this->journalLine((int) $resolvedBank->id, $branchId, $baseAmount, '0.00', $memo),
                    $this->journalLine((int) $giroAccount->id, $branchId, '0.00', $baseAmount, $memo),
                ]
                : [
                    $this->journalLine((int) $giroAccount->id, $branchId, $baseAmount, '0.00', $memo),
                    $this->journalLine((int) $resolvedBank->id, $branchId, '0.00', $baseAmount, $memo),
                ];

            $journal = $this->createJournalEntry->execute([
                'entry_date' => $clearedDate,
                'reference' => $locked->document_number,
                'description' => "Post-Dated Check Clear {$locked->document_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PostDatedCheck::class,
                'source_id' => $locked->id,
                'branch_id' => $locked->branch_id,
                'company_id' => $locked->company_id,
                'lines' => $lines,
            ]);

            PostDatedCheckJournal::query()->create([
                'post_dated_check_id' => $locked->id,
                'stage' => PostDatedCheckJournal::STAGE_CLEARED,
                'book_code' => PostDatedCheckJournal::BOOK_STATUTORY,
                'journal_entry_id' => $journal->id,
            ]);

            $locked->update([
                'status' => PostDatedCheck::STATUS_CLEARED,
                'cleared_date' => $clearedDate,
                'bank_account_id' => $bankAccountId,
            ]);

            return $this->loadForResponse($locked->fresh());
        });
    }

    /**
     * Tahap 3 — giro ditolak (bounce): jurnal pembalik tahap 1 + pemulihan sisa dokumen.
     *
     * @param  array<string, mixed>  $data
     */
    public function bounce(PostDatedCheck $postDatedCheck, array $data): PostDatedCheck
    {
        return DB::transaction(function () use ($postDatedCheck, $data): PostDatedCheck {
            $locked = PostDatedCheck::query()->whereKey($postDatedCheck->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [PostDatedCheck::STATUS_RECEIVED, PostDatedCheck::STATUS_DEPOSITED], true)) {
                throw ApiErrorException::translated(422, 'post_dated_check.invalid_status', 'post_dated_check.invalid_status');
            }

            $bouncedDate = Carbon::parse((string) ($data['bounced_date'] ?? ''))->toDateString();
            $reason = trim((string) ($data['bounce_reason'] ?? ''));

            $receivedJournal = PostDatedCheckJournal::query()
                ->where('post_dated_check_id', $locked->id)
                ->where('stage', PostDatedCheckJournal::STAGE_RECEIVED)
                ->where('book_code', PostDatedCheckJournal::BOOK_STATUTORY)
                ->first();

            if ($receivedJournal === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.journal_missing', 'post_dated_check.journal_missing');
            }

            $reversal = $this->reverseDocumentJournal->execute(
                $locked,
                $locked->document_number,
                'Post-Dated Check',
                $bouncedDate,
                'system',
                (int) $receivedJournal->journal_entry_id,
            );

            if ($reversal === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.journal_missing', 'post_dated_check.journal_missing');
            }

            PostDatedCheckJournal::query()->create([
                'post_dated_check_id' => $locked->id,
                'stage' => PostDatedCheckJournal::STAGE_BOUNCED,
                'book_code' => PostDatedCheckJournal::BOOK_STATUTORY,
                'journal_entry_id' => $reversal->id,
            ]);

            $allocations = PostDatedCheckAllocation::query()
                ->where('post_dated_check_id', $locked->id)
                ->get();

            foreach ($allocations as $allocation) {
                $allocatedAmount = bcadd((string) $allocation->allocated_amount, '0', 2);

                if ($locked->direction === PostDatedCheck::DIRECTION_RECEIVABLE) {
                    $invoice = CustomerInvoice::query()
                        ->whereKey($allocation->customer_invoice_id)
                        ->lockForUpdate()
                        ->first();

                    if ($invoice === null) {
                        continue;
                    }

                    $invoice->forceFill([
                        'amount_received' => bcsub((string) $invoice->amount_received, $allocatedAmount, 2),
                        'amount_due' => bcadd((string) $invoice->amount_due, $allocatedAmount, 2),
                    ])->save();
                    $invoice->updatePaymentStatus();
                } else {
                    $bill = SupplierBill::query()
                        ->whereKey($allocation->supplier_bill_id)
                        ->lockForUpdate()
                        ->first();

                    if ($bill === null) {
                        continue;
                    }

                    $bill->forceFill([
                        'amount_paid' => bcsub((string) $bill->amount_paid, $allocatedAmount, 2),
                        'amount_due' => bcadd((string) $bill->amount_due, $allocatedAmount, 2),
                    ])->save();
                    $bill->updatePaymentStatus();
                }
            }

            $locked->update([
                'status' => PostDatedCheck::STATUS_BOUNCED,
                'bounced_date' => $bouncedDate,
                'bounce_reason' => $reason,
            ]);

            return $this->loadForResponse($locked->fresh());
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildStageOneLines(
        string $direction,
        bool $isForeign,
        int $giroAccountId,
        int $controlAccountId,
        int $branchId,
        string $baseAmount,
        string $docBaseTotal,
        string $realizedTotal,
        string $issueDate,
        string $documentNumber,
        string $memo,
    ): array {
        if ($direction === PostDatedCheck::DIRECTION_RECEIVABLE) {
            $lines = [
                $this->journalLine($giroAccountId, $branchId, $baseAmount, '0.00', $memo),
                $this->journalLine($controlAccountId, $branchId, '0.00', $isForeign ? $docBaseTotal : $baseAmount, $memo),
            ];
        } else {
            $lines = [
                $this->journalLine($controlAccountId, $branchId, $isForeign ? $docBaseTotal : $baseAmount, '0.00', $memo),
                $this->journalLine($giroAccountId, $branchId, '0.00', $baseAmount, $memo),
            ];
        }

        if ($isForeign) {
            $fxLine = $this->realizedFxLine($realizedTotal, $this->resolveControlAccount, $issueDate, "FX {$documentNumber}");

            if ($fxLine !== null) {
                $fxLine['branch_id'] = $branchId;
                $lines[] = $fxLine;
            }
        }

        return $lines;
    }

    /**
     * @return array{account_id: int, branch_id: int, debit: float, credit: float, memo: string}
     */
    private function journalLine(int $accountId, int $branchId, string $debit, string $credit, string $memo): array
    {
        return [
            'account_id' => $accountId,
            'branch_id' => $branchId,
            'debit' => round((float) $debit, 2),
            'credit' => round((float) $credit, 2),
            'memo' => $memo,
        ];
    }

    /**
     * @return array<int, string> document id => allocated amount (2 decimals)
     */
    private function normalizeAllocations(mixed $raw, string $direction): array
    {
        if (! is_array($raw) || $raw === []) {
            throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
        }

        $normalized = [];

        foreach ($raw as $row) {
            if (! is_array($row)) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            $invoiceId = $this->nullableInt($row['customer_invoice_id'] ?? null);
            $billId = $this->nullableInt($row['supplier_bill_id'] ?? null);

            if (($invoiceId === null) === ($billId === null)) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if ($direction === PostDatedCheck::DIRECTION_RECEIVABLE && $invoiceId === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if ($direction === PostDatedCheck::DIRECTION_PAYABLE && $billId === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            $documentId = (int) ($direction === PostDatedCheck::DIRECTION_RECEIVABLE ? $invoiceId : $billId);
            $allocatedAmount = $this->normalizeMoney($row['allocated_amount'] ?? null, 'allocated_amount');

            if (bccomp($allocatedAmount, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'allocations' => __('post_dated_check.allocation_amount_invalid'),
                ]);
            }

            $normalized[$documentId] = isset($normalized[$documentId])
                ? bcadd($normalized[$documentId], $allocatedAmount, 2)
                : $allocatedAmount;
        }

        return $normalized;
    }

    /**
     * @param  list<int>  $ids
     * @return EloquentCollection<int, CustomerInvoice|SupplierBill>
     */
    private function loadAllocationDocuments(string $direction, array $ids): EloquentCollection
    {
        if ($ids === []) {
            throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
        }

        $query = $direction === PostDatedCheck::DIRECTION_RECEIVABLE
            ? CustomerInvoice::query()->whereIn('id', $ids)
            : SupplierBill::query()->whereIn('id', $ids);

        /** @var EloquentCollection<int, CustomerInvoice|SupplierBill> $documents */
        $documents = $query->lockForUpdate()->get()->keyBy('id');

        if ($documents->count() !== count($ids)) {
            throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
        }

        return $documents;
    }

    /**
     * @param  array<int, string>  $allocations
     * @param  EloquentCollection<int, CustomerInvoice|SupplierBill>  $documents
     */
    private function assertAllocationsEligible(
        string $direction,
        array $allocations,
        EloquentCollection $documents,
        int $companyId,
        int $branchId,
        ?int $customerId,
        ?int $supplierId,
        string $currency,
        string $totalAmount,
    ): void {
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();
        $eligibleStatuses = $direction === PostDatedCheck::DIRECTION_RECEIVABLE
            ? ['sent', 'partially_paid', 'overdue']
            : ['confirmed', 'partially_paid', 'overdue'];
        $sum = '0.00';

        foreach ($allocations as $documentId => $allocatedAmount) {
            /** @var CustomerInvoice|SupplierBill|null $document */
            $document = $documents->get($documentId);

            if ($document === null) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            $documentCompanyId = $document->company_id !== null ? (int) $document->company_id : $defaultCompanyId;

            if ($documentCompanyId !== $companyId || (int) $document->branch_id !== $branchId) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if ($direction === PostDatedCheck::DIRECTION_RECEIVABLE) {
                if (! $document instanceof CustomerInvoice || (int) $document->customer_id !== $customerId) {
                    throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
                }
            } elseif (! $document instanceof SupplierBill || (int) $document->supplier_id !== $supplierId) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if (! in_array($document->status, $eligibleStatuses, true)) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if (bccomp((string) $document->amount_due, '0', 2) <= 0
                || bccomp($allocatedAmount, (string) $document->amount_due, 2) > 0) {
                throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
            }

            if (strtoupper((string) $document->currency) !== $currency) {
                throw ApiErrorException::translated(422, 'fx.allocation_currency_mismatch', 'fx.allocation_currency_mismatch');
            }

            $sum = bcadd($sum, $allocatedAmount, 2);
        }

        if (bccomp($sum, $totalAmount, 2) !== 0) {
            throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveBankAccountId(PostDatedCheck $check, array $data): int
    {
        $bankAccountId = array_key_exists('bank_account_id', $data) && $data['bank_account_id'] !== null
            ? $this->nullableInt($data['bank_account_id'])
            : $this->nullableInt($check->bank_account_id);

        if ($bankAccountId === null) {
            throw ApiErrorException::translated(422, 'post_dated_check.bank_account_required', 'post_dated_check.bank_account_required');
        }

        if (! Account::query()->whereKey($bankAccountId)->exists()) {
            throw ApiErrorException::translated(422, 'post_dated_check.bank_account_invalid', 'post_dated_check.bank_account_invalid');
        }

        return $bankAccountId;
    }

    private function resolveGiroAccount(string $direction, string $entryDate): Account
    {
        $settingKey = $direction === PostDatedCheck::DIRECTION_RECEIVABLE
            ? 'giro_receivable_account_id'
            : 'giro_payable_account_id';
        $fallbackCode = $direction === PostDatedCheck::DIRECTION_RECEIVABLE ? '11150' : '21170';
        $coaVersion = $this->resolveControlAccount->resolveVersion($entryDate);

        return $this->resolveControlAccount->resolveSettingAccount($settingKey, $fallbackCode, (int) $coaVersion->id);
    }

    private function generateDocumentNumber(int $companyId, string $direction, string $issueDate): string
    {
        $prefix = $direction === PostDatedCheck::DIRECTION_RECEIVABLE ? 'GM-AR' : 'GM-AP';
        $base = sprintf('%s-%s-', $prefix, Carbon::parse($issueDate)->format('Y'));

        $last = PostDatedCheck::query()
            ->where('company_id', $companyId)
            ->where('document_number', 'like', $base . '%')
            ->orderByDesc('document_number')
            ->value('document_number');

        $sequence = 1;

        if (is_string($last) && preg_match('/-(\d+)$/', $last, $matches) === 1) {
            $sequence = (int) $matches[1] + 1;
        }

        return $base . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function assertDirection(string $direction): void
    {
        if (! in_array($direction, PostDatedCheck::DIRECTIONS, true)) {
            throw ValidationException::withMessages([
                'direction' => __('post_dated_check.direction_invalid'),
            ]);
        }
    }

    private function assertBranchInCompany(int $branchId, int $companyId): void
    {
        $branchCompanyId = Branch::query()->whereKey($branchId)->value('company_id');

        if ($branchCompanyId !== null && (int) $branchCompanyId !== $companyId) {
            throw ApiErrorException::translated(422, 'post_dated_check.document_ineligible', 'post_dated_check.document_ineligible');
        }
    }

    private function normalizeMoney(mixed $value, string $field): string
    {
        $plain = $this->toPlainDecimal($value);

        if ($plain === null) {
            throw ValidationException::withMessages([
                $field => __('post_dated_check.field_numeric', ['attribute' => $field]),
            ]);
        }

        return bcadd($plain, '0', 2);
    }

    private function toPlainDecimal(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }

            $text = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');

            return $text === '' || $text === '-0' ? '0' : $text;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);

        return preg_match('/^[+-]?\d+(?:\.\d+)?$/', $text) === 1 ? $text : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? (int) $value : null;
    }

    private function loadForResponse(PostDatedCheck $postDatedCheck): PostDatedCheck
    {
        return $postDatedCheck->load(PostDatedCheck::RESOURCE_RELATIONS);
    }
}
