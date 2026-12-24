<?php

namespace App\Services\AnomalyGuard;

use App\Models\ApPayment;
use App\Models\FinancialAnomalyAlert;
use App\Models\JournalEntry;
use App\Models\SupplierBill;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evaluator deterministik zero-LLM untuk Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 *
 * Empat aturan atas buku STATUTORY dalam jendela lookback terbatas:
 * 1. DUPLICATE_SUPPLIER_BILL — tagihan ganda supplier dalam 7 hari.
 * 2. OFF_HOURS_MANUAL_JOURNAL — jurnal manual di luar jam kerja WIB di atas ambang material.
 * 3. UNIT_PRICE_SPIKE — harga satuan ternormalisasi FX >= 1,5x rata-rata historis (min. 3 baris).
 * 4. SPLIT_PAYMENT_THRESHOLD — pembayaran terpecah di bawah ambang namun total harian >= ambang.
 *
 * Jurnal opening/closing/system/cutover selalu dikecualikan (PSAK & cutover exemption).
 * Semua metrik bukti berupa skalar (tanpa PII/rahasia).
 */
class FinancialAnomalyRuleEvaluator
{
    public const WIB_TIMEZONE = 'Asia/Jakarta';

    public const DUPLICATE_BILL_WINDOW_DAYS = 7;

    public const OFF_HOURS_THRESHOLD_BASE = '10000000';

    public const UNIT_PRICE_SPIKE_RATIO = '1.50';

    public const UNIT_PRICE_HISTORY_MIN_ROWS = 3;

    public const SPLIT_PAYMENT_THRESHOLD_BASE = '50000000';

    /**
     * @var list<string>
     */
    public const ACTIVE_BILL_STATUSES = [
        'confirmed',
        'partially_paid',
        'paid',
        'overdue',
        'pending_match_approval',
    ];

    /**
     * @var list<string>
     */
    public const CONFIRMED_BILL_STATUSES = [
        'confirmed',
        'partially_paid',
        'paid',
        'overdue',
    ];

    /**
     * @return list<array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}>
     */
    public function evaluate(int $companyId, ?int $branchId, int $lookbackDays): array
    {
        $lookbackDays = max(1, min(90, $lookbackDays));
        $since = now()->subDays($lookbackDays)->startOfDay();

        return [
            ...$this->duplicateSupplierBills($companyId, $branchId, $since),
            ...$this->offHoursManualJournals($companyId, $branchId, $since),
            ...$this->unitPriceSpikes($companyId, $branchId, $since),
            ...$this->splitPaymentThresholds($companyId, $branchId, $since),
        ];
    }

    /**
     * @return list<array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}>
     */
    private function duplicateSupplierBills(int $companyId, ?int $branchId, CarbonInterface $since): array
    {
        $query = SupplierBill::query()
            ->where('company_id', $companyId)
            ->whereIn('status', self::ACTIVE_BILL_STATUSES)
            ->where('is_opening_balance', false)
            ->whereDate('bill_date', '>=', $since->toDateString())
            ->where('grand_total', '>', 0)
            ->orderBy('supplier_id')
            ->orderBy('bill_date')
            ->orderBy('id');

        $this->applyBranchFilter($query, $branchId);

        $candidates = [];
        $seenSubjects = [];

        foreach ($query->get()->groupBy('supplier_id') as $supplierBills) {
            $bills = $supplierBills->values();
            $count = $bills->count();

            for ($index = 1; $index < $count; $index++) {
                /** @var SupplierBill $bill */
                $bill = $bills[$index];

                for ($earlier = $index - 1; $earlier >= 0; $earlier--) {
                    /** @var SupplierBill $other */
                    $other = $bills[$earlier];

                    if (! $this->withinDays($other, $bill, self::DUPLICATE_BILL_WINDOW_DAYS)) {
                        continue;
                    }

                    $invoiceA = $this->normalizedReference($bill->supplier_invoice_number);
                    $invoiceB = $this->normalizedReference($other->supplier_invoice_number);
                    $invoiceMatch = $invoiceA !== '' && $invoiceA === $invoiceB;
                    $amountMatch = strtoupper((string) $bill->currency) === strtoupper((string) $other->currency)
                        && bccomp((string) $bill->grand_total, (string) $other->grand_total, 2) === 0;

                    if (! $invoiceMatch && ! $amountMatch) {
                        continue;
                    }

                    if (isset($seenSubjects[$bill->id])) {
                        break;
                    }

                    $seenSubjects[$bill->id] = true;
                    $basis = $invoiceMatch && $amountMatch
                        ? 'invoice_number_and_amount'
                        : ($invoiceMatch ? 'invoice_number' : 'amount_window');

                    $candidates[] = $this->candidate(
                        FinancialAnomalyAlert::RULE_DUPLICATE_SUPPLIER_BILL,
                        FinancialAnomalyAlert::SEVERITY_HIGH,
                        'supplier_bill',
                        (int) $bill->id,
                        $bill->bill_number ?? $bill->supplier_invoice_number,
                        (int) $bill->branch_id,
                        sprintf(
                            'Supplier bill %s duplicates bill %s for supplier #%d within %d days.',
                            $bill->bill_number ?? ('#' . $bill->id),
                            $other->bill_number ?? ('#' . $other->id),
                            (int) $bill->supplier_id,
                            self::DUPLICATE_BILL_WINDOW_DAYS,
                        ),
                        [
                            'supplier_id' => (int) $bill->supplier_id,
                            'duplicate_of_bill_id' => (int) $other->id,
                            'duplicate_of_bill_number' => $other->bill_number,
                            'grand_total' => (string) $bill->grand_total,
                            'currency' => (string) $bill->currency,
                            'bill_date' => $this->dateString($bill->bill_date),
                            'duplicate_of_bill_date' => $this->dateString($other->bill_date),
                            'match_basis' => $basis,
                        ],
                    );

                    break;
                }
            }
        }

        return $candidates;
    }

    /**
     * @return list<array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}>
     */
    private function offHoursManualJournals(int $companyId, ?int $branchId, CarbonInterface $since): array
    {
        $query = JournalEntry::query()
            ->where('company_id', $companyId)
            ->where('status', 'posted')
            ->whereNotIn('journal_type', ['opening', 'closing', 'system'])
            ->where(function (Builder $inner): void {
                $inner->whereNull('source_type')
                    ->orWhere('source_type', '')
                    ->orWhere('source_type', 'manual')
                    // Pembalik jurnal manual juga diposting langsung oleh pengguna (#2048).
                    ->orWhere('source_type', (new JournalEntry)->getMorphClass());
            })
            ->where(function (Builder $inner) use ($since): void {
                $inner->where('posted_at', '>=', $since)
                    ->orWhere(function (Builder $missingPostedAt) use ($since): void {
                        $missingPostedAt->whereNull('posted_at')
                            ->whereDate('entry_date', '>=', $since->toDateString());
                    });
            })
            ->withSum('lines as total_debit', 'debit')
            ->orderBy('id');

        $this->applyBranchFilter($query, $branchId);

        if (Schema::hasColumn('journal_entries', 'is_opening_balance')) {
            $query->where('is_opening_balance', false);
        }

        if (Schema::hasColumn('journal_entries', 'book_code')) {
            $query->where(fn (Builder $book) => $book
                ->where('book_code', FinancialAnomalyAlert::BOOK_STATUTORY)
                ->orWhereNull('book_code'));
        }

        $threshold = $this->numericConfig(
            'anomaly_guard.off_hours_threshold_base',
            self::OFF_HOURS_THRESHOLD_BASE,
            allowZero: true,
        );

        $candidates = [];

        foreach ($query->get() as $journal) {
            if ($this->isCutoverJournal($journal)) {
                continue;
            }

            $totalDebit = bcadd('0', (string) ($journal->getAttribute('total_debit') ?? '0'), 2);

            if (bccomp($totalDebit, $threshold, 2) < 0) {
                continue;
            }

            $postedAt = $journal->posted_at ?? $journal->created_at ?? $journal->entry_date;

            $local = $this->toWib($postedAt);
            $isWeekend = $local->isSaturday() || $local->isSunday();
            $hour = (int) $local->format('G');
            $isOffHours = $hour < 6 || $hour >= 22;

            if (! $isWeekend && ! $isOffHours) {
                continue;
            }

            $candidates[] = $this->candidate(
                FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL,
                FinancialAnomalyAlert::SEVERITY_MEDIUM,
                'journal_entry',
                (int) $journal->id,
                $journal->entry_number,
                $journal->branch_id !== null ? (int) $journal->branch_id : null,
                sprintf(
                    'Manual journal %s was posted outside business hours (%s WIB) with debit total %s.',
                    $journal->entry_number,
                    $local->format('Y-m-d H:i'),
                    $totalDebit,
                ),
                [
                    'entry_number' => (string) $journal->entry_number,
                    'journal_type' => (string) $journal->journal_type,
                    'source_type' => $journal->source_type !== null ? (string) $journal->source_type : null,
                    'total_debit' => $totalDebit,
                    'threshold_base' => $threshold,
                    'posted_at_wib' => $local->toIso8601String(),
                    'local_day' => $local->englishDayOfWeek,
                    'local_time' => $local->format('H:i'),
                    'is_weekend' => $isWeekend,
                    'is_off_hours' => $isOffHours,
                ],
            );
        }

        return $candidates;
    }

    /**
     * @return list<array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}>
     */
    private function unitPriceSpikes(int $companyId, ?int $branchId, CarbonInterface $since): array
    {
        $columns = [
            'i.id as item_id',
            'i.supplier_bill_id as bill_id',
            'i.product_id',
            'i.unit_price',
            'b.branch_id',
            'b.bill_number',
            'b.bill_date',
            'b.currency',
            'b.exchange_rate',
        ];

        $candidateQuery = $this->supplierBillItemBaseQuery($companyId);

        if ($branchId !== null) {
            $candidateQuery->where('b.branch_id', $branchId);
        }

        $candidateRows = $candidateQuery
            ->whereDate('b.bill_date', '>=', $since->toDateString())
            ->orderBy('b.bill_date')
            ->orderBy('b.id')
            ->orderBy('i.id')
            ->get($columns);

        if ($candidateRows->isEmpty()) {
            return [];
        }

        $productIds = $candidateRows
            ->pluck('product_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $historyRows = $this->supplierBillItemBaseQuery($companyId)
            ->whereIn('i.product_id', $productIds)
            ->orderBy('b.bill_date')
            ->orderBy('b.id')
            ->orderBy('i.id')
            ->get($columns);

        /** @var array<int, list<object>> $historyByProduct */
        $historyByProduct = [];

        foreach ($historyRows as $historyRow) {
            $historyByProduct[(int) $historyRow->product_id][] = $historyRow;
        }

        $ratio = $this->numericConfig('anomaly_guard.unit_price_spike_ratio', self::UNIT_PRICE_SPIKE_RATIO);
        $candidates = [];

        foreach ($candidateRows as $row) {
            $history = [];
            $rowBillDate = (string) $row->bill_date;
            $rowBillId = (int) $row->bill_id;

            foreach ($historyByProduct[(int) $row->product_id] ?? [] as $historyRow) {
                $historyDate = (string) $historyRow->bill_date;
                $historyBillId = (int) $historyRow->bill_id;

                if ($historyDate < $rowBillDate || ($historyDate === $rowBillDate && $historyBillId < $rowBillId)) {
                    $history[] = $historyRow;
                }
            }

            if (count($history) < self::UNIT_PRICE_HISTORY_MIN_ROWS) {
                continue;
            }

            $sum = '0';

            foreach ($history as $historyRow) {
                $sum = bcadd(
                    $sum,
                    $this->normalizedBasePrice((string) $historyRow->unit_price, $historyRow->exchange_rate),
                    6,
                );
            }

            $average = bcdiv($sum, (string) count($history), 6);

            if (bccomp($average, '0', 6) <= 0) {
                continue;
            }

            $basePrice = $this->normalizedBasePrice((string) $row->unit_price, $row->exchange_rate);
            $thresholdPrice = bcmul($average, $ratio, 6);

            if (bccomp($basePrice, $thresholdPrice, 6) < 0) {
                continue;
            }

            $candidates[] = $this->candidate(
                FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE,
                FinancialAnomalyAlert::SEVERITY_HIGH,
                'supplier_bill_item',
                (int) $row->item_id,
                $row->bill_number !== null ? (string) $row->bill_number : null,
                $row->branch_id !== null ? (int) $row->branch_id : null,
                sprintf(
                    'Bill item #%d for product #%d has FX-normalized unit price %s, %sx the prior average %s (%d rows).',
                    (int) $row->item_id,
                    (int) $row->product_id,
                    $basePrice,
                    bcdiv($basePrice, $average, 4),
                    $average,
                    count($history),
                ),
                [
                    'product_id' => (int) $row->product_id,
                    'supplier_bill_id' => (int) $row->bill_id,
                    'unit_price' => (string) $row->unit_price,
                    'exchange_rate' => (string) ($row->exchange_rate ?? '1'),
                    'base_unit_price' => $basePrice,
                    'historical_avg_base_unit_price' => $average,
                    'historical_count' => count($history),
                    'ratio_threshold' => $ratio,
                ],
            );
        }

        return $candidates;
    }

    /**
     * @return list<array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}>
     */
    private function splitPaymentThresholds(int $companyId, ?int $branchId, CarbonInterface $since): array
    {
        $query = ApPayment::query()
            ->where('company_id', $companyId)
            ->whereNotIn('status', ['cancelled', 'void'])
            ->whereDate('payment_date', '>=', $since->toDateString())
            ->orderBy('payment_date')
            ->orderBy('id');

        $this->applyBranchFilter($query, $branchId);

        $threshold = $this->numericConfig(
            'anomaly_guard.split_payment_threshold_base',
            self::SPLIT_PAYMENT_THRESHOLD_BASE,
            allowZero: true,
        );

        /** @var array<string, list<array{payment: ApPayment, base: string}>> $groups */
        $groups = [];

        foreach ($query->get() as $payment) {
            $date = $this->dateString($payment->payment_date);
            $key = ((int) $payment->branch_id) . '|' . ((int) $payment->supplier_id) . '|' . $date;
            $groups[$key][] = [
                'payment' => $payment,
                'base' => $this->paymentBaseAmount($payment),
            ];
        }

        $candidates = [];

        foreach ($groups as $items) {
            if (count($items) < 2) {
                continue;
            }

            $sum = '0';
            $allBelow = true;

            foreach ($items as $item) {
                $sum = bcadd($sum, $item['base'], 2);

                if (bccomp($item['base'], $threshold, 2) >= 0) {
                    $allBelow = false;

                    break;
                }
            }

            if (! $allBelow || bccomp($sum, $threshold, 2) < 0) {
                continue;
            }

            $first = $items[0]['payment'];
            $last = $items[count($items) - 1]['payment'];
            $date = $this->dateString($first->payment_date);

            $candidates[] = $this->candidate(
                FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD,
                FinancialAnomalyAlert::SEVERITY_CRITICAL,
                'ap_payment',
                (int) $first->id,
                $first->payment_number,
                (int) $first->branch_id,
                sprintf(
                    'Supplier #%d received %d payments on %s below threshold %s totaling %s.',
                    (int) $first->supplier_id,
                    count($items),
                    $date,
                    $threshold,
                    $sum,
                ),
                [
                    'supplier_id' => (int) $first->supplier_id,
                    'payment_date' => $date,
                    'payment_count' => count($items),
                    'daily_total_base' => $sum,
                    'threshold_base' => $threshold,
                    'earliest_payment_id' => (int) $first->id,
                    'latest_payment_id' => (int) $last->id,
                    'branch_id' => (int) $first->branch_id,
                ],
            );
        }

        return $candidates;
    }

    private function supplierBillItemBaseQuery(int $companyId): QueryBuilder
    {
        return DB::table('supplier_bill_items as i')
            ->join('supplier_bills as b', 'b.id', '=', 'i.supplier_bill_id')
            ->where('b.company_id', $companyId)
            ->whereIn('b.status', self::CONFIRMED_BILL_STATUSES)
            ->where('b.is_opening_balance', false)
            ->where('i.is_opening_balance', false)
            ->whereNotNull('i.product_id');
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function applyBranchFilter(Builder $query, ?int $branchId, string $column = 'branch_id'): void
    {
        if ($branchId !== null) {
            $query->where($column, $branchId);
        }
    }

    private function withinDays(SupplierBill $earlier, SupplierBill $later, int $days): bool
    {
        $earlierDate = CarbonImmutable::parse($this->dateString($earlier->bill_date));
        $laterDate = CarbonImmutable::parse($this->dateString($later->bill_date));

        return $laterDate->greaterThanOrEqualTo($earlierDate)
            && $laterDate->lessThanOrEqualTo($earlierDate->addDays($days));
    }

    private function isCutoverJournal(JournalEntry $journal): bool
    {
        $entryNumber = strtoupper((string) $journal->entry_number);
        $reference = strtoupper((string) $journal->reference);
        $journalType = strtolower((string) $journal->journal_type);

        return str_starts_with($entryNumber, 'OB-')
            || str_starts_with($reference, 'CUTOVER-OB-')
            || in_array($journalType, ['opening', 'closing', 'system'], true);
    }

    private function toWib(DateTimeInterface|string $value): CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone(self::WIB_TIMEZONE);
        }

        return CarbonImmutable::parse($value, (string) config('app.timezone', 'UTC'))
            ->setTimezone(self::WIB_TIMEZONE);
    }

    private function dateString(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    private function normalizedReference(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    private function normalizedBasePrice(string $amount, mixed $rate): string
    {
        return bcmul($amount, $this->rateOrOne($rate), 6);
    }

    private function paymentBaseAmount(ApPayment $payment): string
    {
        $base = $payment->base_amount;

        if ($base !== null) {
            return bcadd('0', (string) $base, 2);
        }

        return bcmul((string) $payment->total_amount, $this->rateOrOne($payment->exchange_rate), 2);
    }

    private function rateOrOne(mixed $rate): string
    {
        if (! is_numeric($rate)) {
            return '1';
        }

        $numeric = (string) $rate;

        return bccomp($numeric, '0', 6) > 0 ? $numeric : '1';
    }

    private function numericConfig(string $key, string $default, bool $allowZero = false): string
    {
        $value = config($key, $default);

        if (! is_numeric($value)) {
            return $default;
        }

        $numeric = (string) $value;
        $comparison = bccomp($numeric, '0', 6);

        if ($comparison < 0 || (! $allowZero && $comparison === 0)) {
            return $default;
        }

        return $numeric;
    }

    /**
     * @param  array<string, scalar|null>  $evidence
     * @return array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}
     */
    private function candidate(
        string $ruleCode,
        string $severity,
        string $subjectType,
        int $subjectId,
        ?string $subjectReference,
        ?int $branchId,
        string $summary,
        array $evidence,
    ): array {
        $reference = $subjectReference !== null ? trim($subjectReference) : null;

        if ($reference === '') {
            $reference = null;
        }

        return [
            'rule_code' => $ruleCode,
            'severity' => $severity,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'subject_reference' => $reference !== null ? mb_substr($reference, 0, 120) : null,
            'branch_id' => $branchId,
            'summary' => mb_substr($summary, 0, 500),
            'evidence' => $evidence,
        ];
    }
}
