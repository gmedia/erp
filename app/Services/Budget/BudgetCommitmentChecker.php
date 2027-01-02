<?php

namespace App\Services\Budget;

use App\Exceptions\ApiErrorException;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Evaluates purchasing commitments (PR/PO) against active (approved/locked) budgets
 * using BCMath decimal arithmetic without double-counting PR-to-PO conversions.
 *
 * Note: The current `budgets` / `budget_lines` schema is scoped per company, fiscal year,
 * account, and date period (no `branch_id` / `department_id` columns). Branch and department
 * arguments are accepted and echoed in warning/summary metadata for API consistency, while
 * budget utilization is computed at the company period level matching `BudgetVarianceService`.
 */
class BudgetCommitmentChecker
{
    private const SCALE = 6;

    /**
     * @var list<string>
     */
    private const ACTIVE_BUDGET_STATUSES = ['approved', 'locked'];

    /**
     * @var list<string>
     */
    private const SPENDING_ACCOUNT_TYPES = ['expense', 'asset'];

    /**
     * PR statuses that represent open (not yet finalized/cancelled) commitments.
     * Draft PRs are excluded because they are not submitted yet.
     *
     * @var list<string>
     */
    private const OPEN_PR_STATUSES = ['pending_approval', 'approved', 'partially_ordered'];

    /**
     * PO statuses that count as open commitments (before billing/closing).
     *
     * @var list<string>
     */
    private const OPEN_PO_STATUSES = ['pending_approval', 'confirmed', 'partially_received', 'fully_received'];

    /**
     * Non-draft, non-rejected, non-cancelled PO statuses whose linked lines supersede PR lines.
     *
     * @var list<string>
     */
    private const PR_COVERING_PO_STATUSES = ['pending_approval', 'confirmed', 'partially_received', 'fully_received', 'closed'];

    /**
     * Posted/confirmed supplier bill statuses that replace open PO commitments with journal actuals.
     *
     * @var list<string>
     */
    private const BILLED_SUPPLIER_BILL_STATUSES = ['confirmed', 'partially_paid', 'paid', 'overdue'];

    public function modeForCompany(int $companyId): string
    {
        $mode = Company::query()->whereKey($companyId)->value('budget_control_mode');

        return in_array($mode, Company::BUDGET_CONTROL_MODES, true)
            ? $mode
            : Company::BUDGET_CONTROL_OFF;
    }

    /**
     * Evaluate a PR or PO according to its owning company's `budget_control_mode`.
     * Short-circuits immediately when mode is `off`. Throws 422 `budget.exceeded` when mode is `block`.
     *
     * @return array{
     *     mode: string,
     *     exceeded: bool,
     *     warnings: list<array<string, mixed>>,
     *     summary: array<string, mixed>|null,
     * }
     *
     * @throws ApiErrorException
     */
    public function evaluateForDocument(PurchaseRequest|PurchaseOrder $document): array
    {
        $companyId = $this->resolveDocumentCompanyId($document);

        if ($companyId === null) {
            return $this->offResult();
        }

        $mode = $this->modeForCompany($companyId);

        if ($mode === Company::BUDGET_CONTROL_OFF) {
            return $this->offResult();
        }

        $context = $this->buildDocumentContext($document);
        $result = $this->check(
            companyId: $companyId,
            branchId: $context['branch_id'],
            departmentId: $context['department_id'],
            date: $context['date'],
            candidateLines: $context['candidate_lines'],
            excludePurchaseRequestId: $context['exclude_purchase_request_id'],
            excludePurchaseOrderId: $context['exclude_purchase_order_id'],
        );

        if ($mode === Company::BUDGET_CONTROL_BLOCK && $result['exceeded']) {
            $first = $result['warnings'][0] ?? null;

            throw ApiErrorException::translated(
                422,
                'budget.exceeded',
                'budgets.error.exceeded',
                [
                    'exceeded' => $first['exceeded_amount'] ?? '0.00',
                    'projected' => $first['projected_total'] ?? '0.00',
                    'budget' => $first['budget_amount'] ?? '0.00',
                ],
            );
        }

        return $result;
    }

    /**
     * Compute budget availability, actuals, open commitments, and warnings for candidate lines.
     * Always evaluates active budgets regardless of company mode (used by read-only check endpoints).
     *
     * @param  list<array{account_id?: int|null, purchase_request_item_id?: int|null, quantity?: string|int|float|null, amount: string|int|float}>  $candidateLines
     * @return array{
     *     mode: string,
     *     exceeded: bool,
     *     warnings: list<array<string, mixed>>,
     *     summary: array<string, mixed>|null,
     * }
     */
    public function check(
        int $companyId,
        ?int $branchId,
        ?int $departmentId,
        string $date,
        array $candidateLines,
        ?int $excludePurchaseRequestId = null,
        ?int $excludePurchaseOrderId = null,
    ): array {
        $mode = $this->modeForCompany($companyId);
        $normalizedDate = Carbon::parse($date)->format('Y-m-d');

        $accountAmounts = [];
        $aggregateAmount = $this->zero();
        $hasAggregateLine = false;
        $candidatePrQtyMap = [];

        foreach ($candidateLines as $line) {
            $amount = $this->normalizeDecimal($line['amount']);
            $accountId = isset($line['account_id']) && (int) $line['account_id'] > 0
                ? (int) $line['account_id']
                : null;
            $prItemId = isset($line['purchase_request_item_id']) && (int) $line['purchase_request_item_id'] > 0
                ? (int) $line['purchase_request_item_id']
                : null;
            $qty = isset($line['quantity']) ? $this->normalizeDecimal($line['quantity']) : $this->zero();

            if ($prItemId !== null && bccomp($qty, '0', self::SCALE) > 0) {
                $candidatePrQtyMap[$prItemId] = bcadd($candidatePrQtyMap[$prItemId] ?? $this->zero(), $qty, self::SCALE);
            }

            if ($accountId !== null) {
                $accountAmounts[$accountId] = bcadd($accountAmounts[$accountId] ?? $this->zero(), $amount, self::SCALE);
            } else {
                $hasAggregateLine = true;
                $aggregateAmount = bcadd($aggregateAmount, $amount, self::SCALE);
            }
        }

        $activeLines = $this->loadActiveBudgetLines($companyId, $normalizedDate);

        if ($activeLines->isEmpty()) {
            return [
                'mode' => $mode,
                'exceeded' => false,
                'warnings' => [],
                'summary' => null,
            ];
        }

        $warnings = [];
        $summary = null;

        if ($hasAggregateLine) {
            $spendingLines = $activeLines
                ->filter(static fn (object $line): bool => in_array($line->account_type, self::SPENDING_ACCOUNT_TYPES, true))
                ->values();

            if ($spendingLines->isNotEmpty()) {
                $evaluation = $this->evaluateScope(
                    companyId: $companyId,
                    branchId: $branchId,
                    departmentId: $departmentId,
                    budgetLines: $spendingLines,
                    candidateAmount: $aggregateAmount,
                    includeOpenCommitments: true,
                    excludePurchaseRequestId: $excludePurchaseRequestId,
                    excludePurchaseOrderId: $excludePurchaseOrderId,
                    candidatePrQtyMap: $candidatePrQtyMap,
                    accountId: null,
                );

                $summary = $evaluation['summary'];

                if ($evaluation['warning'] !== null) {
                    $warnings[] = $evaluation['warning'];
                }
            }
        }

        foreach ($accountAmounts as $accountId => $amount) {
            $accountLines = $activeLines
                ->filter(static fn (object $line): bool => (int) $line->account_id === $accountId)
                ->values();

            if ($accountLines->isEmpty()) {
                continue;
            }

            // PR/PO items do not store account_id, so un-tagged PR/PO commitments are never attributed to one account.
            $evaluation = $this->evaluateScope(
                companyId: $companyId,
                branchId: $branchId,
                departmentId: $departmentId,
                budgetLines: $accountLines,
                candidateAmount: $amount,
                includeOpenCommitments: false,
                excludePurchaseRequestId: $excludePurchaseRequestId,
                excludePurchaseOrderId: $excludePurchaseOrderId,
                candidatePrQtyMap: [],
                accountId: $accountId,
            );

            if ($summary === null) {
                $summary = $evaluation['summary'];
            }

            if ($evaluation['warning'] !== null) {
                $warnings[] = $evaluation['warning'];
            }
        }

        return [
            'mode' => $mode,
            'exceeded' => $warnings !== [],
            'warnings' => $warnings,
            'summary' => $summary,
        ];
    }

    /**
     * Per-line and total utilization for one budget, reusing the same actual/commitment queries as check().
     * Used by threshold alerts (#2357); account-level commitments are not attributed per line because PR/PO
     * items do not store account_id, matching check().
     *
     * @return array{
     *     lines: list<array{
     *         budget_line_id: int,
     *         account_id: int,
     *         account_type: string,
     *         period_start: string,
     *         period_end: string,
     *         budget_amount: string,
     *         actual_amount: string,
     *         committed_amount: string,
     *         utilization_percent: string,
     *     }>,
     *     total: array{
     *         budget_amount: string,
     *         actual_amount: string,
     *         committed_amount: string,
     *         utilization_percent: string,
     *     },
     * }
     */
    public function evaluateBudget(Budget $budget): array
    {
        $companyId = (int) $budget->company_id;
        $rows = DB::table('budget_lines')
            ->join('accounts', 'accounts.id', '=', 'budget_lines.account_id')
            ->where('budget_lines.budget_id', $budget->id)
            ->orderBy('budget_lines.id')
            ->get([
                'budget_lines.id',
                'budget_lines.account_id',
                'accounts.type as account_type',
                'budget_lines.period_start',
                'budget_lines.period_end',
                'budget_lines.allocated_amount',
            ]);

        $lineObjects = $rows->map(static function (object $row) use ($budget): stdClass {
            $line = new stdClass;
            $line->id = (int) $row->id;
            $line->fiscal_year_id = (int) $budget->fiscal_year_id;
            $line->account_id = (int) $row->account_id;
            $line->account_type = (string) $row->account_type;
            $line->period_start = Carbon::parse((string) $row->period_start)->format('Y-m-d');
            $line->period_end = Carbon::parse((string) $row->period_end)->format('Y-m-d');
            $line->allocated_amount = $row->allocated_amount;

            return $line;
        })->values();

        if ($lineObjects->isEmpty()) {
            return [
                'lines' => [],
                'total' => [
                    'budget_amount' => '0.00',
                    'actual_amount' => '0.00',
                    'committed_amount' => '0.00',
                    'utilization_percent' => '0.00',
                ],
            ];
        }

        $totalActualRaw = $this->computeActualSpent($companyId, $lineObjects);
        $lineActuals = $this->computeActualSpentByLine($companyId, $budget);
        $windowStart = (string) $lineObjects->first()->period_start;
        $windowEnd = (string) $lineObjects->first()->period_end;

        foreach ($lineObjects as $lineObject) {
            if ((string) $lineObject->period_start < $windowStart) {
                $windowStart = (string) $lineObject->period_start;
            }

            if ((string) $lineObject->period_end > $windowEnd) {
                $windowEnd = (string) $lineObject->period_end;
            }
        }

        $totalCommittedRaw = $this->computeOpenCommitments(
            companyId: $companyId,
            windowStart: $windowStart,
            windowEnd: $windowEnd,
            excludePurchaseRequestId: null,
            excludePurchaseOrderId: null,
            candidatePrQtyMap: [],
        );

        $totalBudgetRaw = $this->zero();
        $lines = [];

        foreach ($lineObjects as $lineObject) {
            $budgetRaw = $this->normalizeDecimal($lineObject->allocated_amount);
            $lineActual = $lineActuals[(int) $lineObject->id] ?? null;
            $actualRaw = $this->actualFromDebitCredit(
                $lineActual['debit'] ?? $this->zero(),
                $lineActual['credit'] ?? $this->zero(),
                (string) $lineObject->account_type,
            );
            $totalBudgetRaw = bcadd($totalBudgetRaw, $budgetRaw, self::SCALE);

            $lines[] = [
                'budget_line_id' => (int) $lineObject->id,
                'account_id' => (int) $lineObject->account_id,
                'account_type' => (string) $lineObject->account_type,
                'period_start' => (string) $lineObject->period_start,
                'period_end' => (string) $lineObject->period_end,
                'budget_amount' => $this->round2($budgetRaw),
                'actual_amount' => $this->round2($actualRaw),
                'committed_amount' => '0.00',
                'utilization_percent' => $this->utilizationPercent($actualRaw, $budgetRaw),
            ];
        }

        return [
            'lines' => $lines,
            'total' => [
                'budget_amount' => $this->round2($totalBudgetRaw),
                'actual_amount' => $this->round2($totalActualRaw),
                'committed_amount' => $this->round2($totalCommittedRaw),
                'utilization_percent' => $this->utilizationPercent(
                    bcadd($totalActualRaw, $totalCommittedRaw, self::SCALE),
                    $totalBudgetRaw,
                ),
            ],
        ];
    }

    /**
     * @return array{mode: string, exceeded: bool, warnings: list<array<string, mixed>>, summary: array<string, mixed>|null}
     */
    private function offResult(): array
    {
        return [
            'mode' => Company::BUDGET_CONTROL_OFF,
            'exceeded' => false,
            'warnings' => [],
            'summary' => null,
        ];
    }

    /**
     * @param  Collection<int, stdClass>  $budgetLines
     * @param  array<int, string>  $candidatePrQtyMap
     * @return array{summary: array<string, mixed>, warning: array<string, mixed>|null}
     */
    private function evaluateScope(
        int $companyId,
        ?int $branchId,
        ?int $departmentId,
        Collection $budgetLines,
        string $candidateAmount,
        bool $includeOpenCommitments,
        ?int $excludePurchaseRequestId,
        ?int $excludePurchaseOrderId,
        array $candidatePrQtyMap,
        ?int $accountId,
    ): array {
        $budgetAmount = $this->zero();
        $windowStart = null;
        $windowEnd = null;
        $budgetIds = [];

        foreach ($budgetLines as $line) {
            $budgetAmount = bcadd($budgetAmount, $this->normalizeDecimal($line->allocated_amount), self::SCALE);
            $start = Carbon::parse((string) $line->period_start)->format('Y-m-d');
            $end = Carbon::parse((string) $line->period_end)->format('Y-m-d');
            $windowStart = $windowStart === null || $start < $windowStart ? $start : $windowStart;
            $windowEnd = $windowEnd === null || $end > $windowEnd ? $end : $windowEnd;
            $budgetIds[] = (int) $line->budget_id;
        }

        $budgetIds = array_values(array_unique($budgetIds));
        $actualSpent = $this->computeActualSpent($companyId, $budgetLines);
        $openCommitments = $includeOpenCommitments
            ? $this->computeOpenCommitments(
                companyId: $companyId,
                windowStart: $windowStart,
                windowEnd: $windowEnd,
                excludePurchaseRequestId: $excludePurchaseRequestId,
                excludePurchaseOrderId: $excludePurchaseOrderId,
                candidatePrQtyMap: $candidatePrQtyMap,
            )
            : $this->zero();

        $committedTotal = bcadd($actualSpent, $openCommitments, self::SCALE);
        $projectedTotal = bcadd($committedTotal, $candidateAmount, self::SCALE);
        $remainingRaw = bcsub($budgetAmount, $committedTotal, self::SCALE);
        $exceededRaw = bcsub($projectedTotal, $budgetAmount, self::SCALE);
        $exceeded = bccomp($exceededRaw, '0', self::SCALE) > 0;

        $firstLine = $budgetLines->first();
        $formatted = [
            'scope' => $accountId !== null ? 'account' : 'company_period',
            'budget_ids' => $budgetIds,
            'period_start' => $windowStart,
            'period_end' => $windowEnd,
            'branch_id' => $branchId,
            'department_id' => $departmentId,
            'account_id' => $accountId,
            'account_code' => $accountId !== null ? (string) $firstLine->account_code : null,
            'account_name' => $accountId !== null ? (string) $firstLine->account_name : null,
            'budget_amount' => $this->round2($budgetAmount),
            'actual_spent' => $this->round2($actualSpent),
            'open_commitments' => $this->round2($openCommitments),
            'candidate_amount' => $this->round2($candidateAmount),
            'projected_total' => $this->round2($projectedTotal),
            'remaining_amount' => $this->round2($remainingRaw),
            'exceeded_amount' => $exceeded ? $this->round2($exceededRaw) : '0.00',
            'exceeded' => $exceeded,
        ];

        $warning = null;

        if ($exceeded) {
            $warning = [
                ...$formatted,
                'message' => $accountId !== null
                    ? __('budgets.warning.exceeded_account_detail', [
                        'account' => trim($formatted['account_code'] . ' ' . $formatted['account_name']),
                        'exceeded' => $formatted['exceeded_amount'],
                        'projected' => $formatted['projected_total'],
                        'budget' => $formatted['budget_amount'],
                    ])
                    : __('budgets.warning.exceeded_detail', [
                        'exceeded' => $formatted['exceeded_amount'],
                        'projected' => $formatted['projected_total'],
                        'budget' => $formatted['budget_amount'],
                    ]),
            ];
        }

        return [
            'summary' => $formatted,
            'warning' => $warning,
        ];
    }

    /**
     * @return Collection<int, stdClass>
     */
    private function loadActiveBudgetLines(int $companyId, string $date): Collection
    {
        return BudgetLine::query()
            ->toBase()
            ->join('budgets', 'budgets.id', '=', 'budget_lines.budget_id')
            ->join('accounts', 'accounts.id', '=', 'budget_lines.account_id')
            ->where('budgets.company_id', $companyId)
            ->whereIn('budgets.status', self::ACTIVE_BUDGET_STATUSES)
            ->where('budget_lines.period_start', '<=', $date)
            ->where('budget_lines.period_end', '>=', $date)
            ->select([
                'budget_lines.id',
                'budget_lines.budget_id',
                'budgets.fiscal_year_id',
                'budget_lines.account_id',
                'accounts.code as account_code',
                'accounts.name as account_name',
                'accounts.type as account_type',
                'budget_lines.period_start',
                'budget_lines.period_end',
                'budget_lines.allocated_amount',
            ])
            ->get();
    }

    /**
     * Sums posted journal entry actuals across matched budget lines, merging overlapping
     * date ranges per `(fiscal_year_id, account_id)` so overlapping budgets never double-count actuals.
     *
     * @param  Collection<int, stdClass>  $budgetLines
     */
    private function computeActualSpent(int $companyId, Collection $budgetLines): string
    {
        /** @var array<string, array{fiscal_year_id: int, account_id: int, account_type: string, ranges: list<array{0: string, 1: string}>}> $groups */
        $groups = [];

        foreach ($budgetLines as $line) {
            $key = $line->fiscal_year_id . ':' . $line->account_id;
            $groups[$key] ??= [
                'fiscal_year_id' => (int) $line->fiscal_year_id,
                'account_id' => (int) $line->account_id,
                'account_type' => (string) $line->account_type,
                'ranges' => [],
            ];
            $groups[$key]['ranges'][] = [
                Carbon::parse((string) $line->period_start)->format('Y-m-d'),
                Carbon::parse((string) $line->period_end)->format('Y-m-d'),
            ];
        }

        if ($groups === []) {
            return $this->zero();
        }

        $conditions = [];

        foreach ($groups as $group) {
            foreach ($this->mergeDateRanges($group['ranges']) as [$start, $end]) {
                $conditions[] = [
                    'fiscal_year_id' => $group['fiscal_year_id'],
                    'account_id' => $group['account_id'],
                    'start' => $start,
                    'end' => $end,
                ];
            }
        }

        if ($conditions === []) {
            return $this->zero();
        }

        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')
            ->where(function ($scope) use ($conditions): void {
                foreach ($conditions as $condition) {
                    $scope->orWhere(function ($inner) use ($condition): void {
                        $inner->where('journal_entry_lines.account_id', $condition['account_id'])
                            ->where('journal_entries.fiscal_year_id', $condition['fiscal_year_id'])
                            ->whereBetween('journal_entries.entry_date', [$condition['start'], $condition['end']]);
                    });
                }
            });

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);

        $rows = $query
            ->groupBy('journal_entry_lines.account_id', 'journal_entries.fiscal_year_id')
            ->selectRaw(
                'journal_entry_lines.account_id as account_id, '
                . 'journal_entries.fiscal_year_id as fiscal_year_id, '
                . 'COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, '
                . 'COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit',
            )
            ->get();

        $actualsByGroup = [];

        foreach ($rows as $row) {
            $actualsByGroup[(int) $row->fiscal_year_id . ':' . (int) $row->account_id] = [
                'debit' => $this->normalizeDecimal($row->total_debit ?? 0),
                'credit' => $this->normalizeDecimal($row->total_credit ?? 0),
            ];
        }

        $totalActual = $this->zero();

        foreach ($groups as $key => $group) {
            $actual = $actualsByGroup[$key] ?? null;

            if ($actual === null) {
                $debit = $this->zero();
                $credit = $this->zero();
            } else {
                $debit = $actual['debit'];
                $credit = $actual['credit'];
            }

            $lineActual = $this->actualFromDebitCredit($debit, $credit, $group['account_type']);

            $totalActual = bcadd($totalActual, $lineActual, self::SCALE);
        }

        return $totalActual;
    }

    /**
     * Fetches posted-journal debit/credit totals for every line of one budget in a single
     * grouped query so callers do not run computeActualSpent() once per line. Lines with no
     * journal entries are omitted (callers treat them as zero), and overlapping lines each
     * receive their own period totals matching per-line computeActualSpent() semantics.
     *
     * @return array<int, array{debit: string, credit: string}>
     */
    private function computeActualSpentByLine(int $companyId, Budget $budget): array
    {
        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('budget_lines', function (JoinClause $join) use ($budget): void {
                $join->on('budget_lines.account_id', '=', 'journal_entry_lines.account_id')
                    ->where('budget_lines.budget_id', '=', $budget->id)
                    ->whereColumn('journal_entries.entry_date', '>=', 'budget_lines.period_start')
                    ->whereColumn('journal_entries.entry_date', '<=', 'budget_lines.period_end');
            })
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.fiscal_year_id', (int) $budget->fiscal_year_id);

        CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId);

        $rows = $query
            ->groupBy('budget_lines.id')
            ->selectRaw(
                'budget_lines.id as budget_line_id, '
                . 'COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, '
                . 'COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit',
            )
            ->get();

        $actuals = [];

        foreach ($rows as $row) {
            $actuals[(int) $row->budget_line_id] = [
                'debit' => $this->normalizeDecimal($row->total_debit ?? 0),
                'credit' => $this->normalizeDecimal($row->total_credit ?? 0),
            ];
        }

        return $actuals;
    }

    private function actualFromDebitCredit(string $debit, string $credit, string $accountType): string
    {
        return in_array($accountType, self::SPENDING_ACCOUNT_TYPES, true)
            ? bcsub($debit, $credit, self::SCALE)
            : bcsub($credit, $debit, self::SCALE);
    }

    /**
     * @param  array<int, string>  $candidatePrQtyMap
     */
    private function computeOpenCommitments(
        int $companyId,
        string $windowStart,
        string $windowEnd,
        ?int $excludePurchaseRequestId,
        ?int $excludePurchaseOrderId,
        array $candidatePrQtyMap,
    ): string {
        $prCommitments = $this->computeOpenPrCommitments(
            companyId: $companyId,
            windowStart: $windowStart,
            windowEnd: $windowEnd,
            excludePurchaseRequestId: $excludePurchaseRequestId,
            excludePurchaseOrderId: $excludePurchaseOrderId,
            candidatePrQtyMap: $candidatePrQtyMap,
        );

        $poCommitments = $this->computeOpenPoCommitments(
            companyId: $companyId,
            windowStart: $windowStart,
            windowEnd: $windowEnd,
            excludePurchaseOrderId: $excludePurchaseOrderId,
        );

        return bcadd($prCommitments, $poCommitments, self::SCALE);
    }

    /**
     * Counts only the unconverted portion of open PRs. Linked non-draft/non-rejected/non-cancelled
     * PO line quantities and the current candidate PO line quantities are deducted so PR->PO
     * conversion is never double-counted (even though `purchase_request_items.quantity_ordered`
     * is not auto-incremented by PO creation).
     *
     * @param  array<int, string>  $candidatePrQtyMap
     */
    private function computeOpenPrCommitments(
        int $companyId,
        string $windowStart,
        string $windowEnd,
        ?int $excludePurchaseRequestId,
        ?int $excludePurchaseOrderId,
        array $candidatePrQtyMap,
    ): string {
        $prQuery = DB::table('purchase_requests')
            ->whereIn('purchase_requests.status', self::OPEN_PR_STATUSES)
            ->whereBetween('purchase_requests.request_date', [$windowStart, $windowEnd])
            ->when(
                $excludePurchaseRequestId !== null,
                static fn ($query) => $query->where('purchase_requests.id', '!=', $excludePurchaseRequestId),
            );

        CompanyQueryScope::applyColumn($prQuery, 'purchase_requests.company_id', $companyId);

        $prs = $prQuery->get(['purchase_requests.id', 'purchase_requests.estimated_amount']);

        if ($prs->isEmpty()) {
            return $this->zero();
        }

        $prIds = $prs->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        $items = DB::table('purchase_request_items')
            ->whereIn('purchase_request_id', $prIds)
            ->get([
                'id',
                'purchase_request_id',
                'quantity',
                'quantity_ordered',
                'estimated_unit_price',
                'estimated_total',
            ]);

        $prsWithItems = $items->pluck('purchase_request_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->flip()
            ->all();

        $total = $this->zero();

        if ($items->isNotEmpty()) {
            $itemIds = $items->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $linkedPoQty = $this->linkedPoQuantitiesByPrItem($companyId, $itemIds, $excludePurchaseOrderId);
            $excludedPoQty = $excludePurchaseOrderId !== null
                ? $this->linkedPoQuantitiesForSinglePo($excludePurchaseOrderId, $itemIds)
                : [];

            foreach ($items as $item) {
                $itemId = (int) $item->id;
                $qty = $this->normalizeDecimal($item->quantity);

                if (bccomp($qty, '0', self::SCALE) <= 0) {
                    continue;
                }

                $storedOrdered = $this->normalizeDecimal($item->quantity_ordered);
                $excludedQty = $excludedPoQty[$itemId] ?? $this->zero();
                $adjustedStoredOrdered = $this->maxZero(bcsub($storedOrdered, $excludedQty, self::SCALE));
                $otherPoQty = $linkedPoQty[$itemId] ?? $this->zero();
                $candidateQty = $candidatePrQtyMap[$itemId] ?? $this->zero();

                $alreadyOrdered = bccomp($adjustedStoredOrdered, $otherPoQty, self::SCALE) >= 0
                    ? $adjustedStoredOrdered
                    : $otherPoQty;
                $coveredQty = bcadd($alreadyOrdered, $candidateQty, self::SCALE);
                $remainingQty = $this->maxZero(bcsub($qty, $coveredQty, self::SCALE));

                if (bccomp($remainingQty, '0', self::SCALE) <= 0) {
                    continue;
                }

                if (bccomp($coveredQty, '0', self::SCALE) === 0 && $item->estimated_total !== null) {
                    $itemRemaining = $this->normalizeDecimal($item->estimated_total);
                } elseif ($item->estimated_unit_price !== null) {
                    $itemRemaining = bcmul($remainingQty, $this->normalizeDecimal($item->estimated_unit_price), self::SCALE);
                } elseif ($item->estimated_total !== null) {
                    $unitPrice = bcdiv($this->normalizeDecimal($item->estimated_total), $qty, self::SCALE);
                    $itemRemaining = bcmul($remainingQty, $unitPrice, self::SCALE);
                } else {
                    $itemRemaining = $this->zero();
                }

                $total = bcadd($total, $itemRemaining, self::SCALE);
            }
        }

        // Header-only PRs (no line items) fall back to their header estimated_amount.
        foreach ($prs as $pr) {
            if (isset($prsWithItems[(int) $pr->id])) {
                continue;
            }

            $total = bcadd($total, $this->normalizeDecimal($pr->estimated_amount ?? 0), self::SCALE);
        }

        return $total;
    }

    /**
     * Counts only the unbilled portion of open POs (in base currency via `exchange_rate`).
     */
    private function computeOpenPoCommitments(
        int $companyId,
        string $windowStart,
        string $windowEnd,
        ?int $excludePurchaseOrderId,
    ): string {
        $poQuery = DB::table('purchase_orders')
            ->whereIn('purchase_orders.status', self::OPEN_PO_STATUSES)
            ->whereBetween('purchase_orders.order_date', [$windowStart, $windowEnd])
            ->when(
                $excludePurchaseOrderId !== null,
                static fn ($query) => $query->where('purchase_orders.id', '!=', $excludePurchaseOrderId),
            );

        CompanyQueryScope::applyColumn($poQuery, 'purchase_orders.company_id', $companyId);

        $pos = $poQuery->get([
            'purchase_orders.id',
            'purchase_orders.grand_total',
            'purchase_orders.base_grand_total',
            'purchase_orders.exchange_rate',
        ]);

        if ($pos->isEmpty()) {
            return $this->zero();
        }

        $poRates = [];
        $poIds = [];

        foreach ($pos as $po) {
            $id = (int) $po->id;
            $poIds[] = $id;
            $rate = $this->normalizeDecimal($po->exchange_rate ?? 0);
            $poRates[$id] = bccomp($rate, '0', self::SCALE) > 0 ? $rate : '1.000000';
        }

        $items = DB::table('purchase_order_items')
            ->whereIn('purchase_order_id', $poIds)
            ->get(['id', 'purchase_order_id', 'quantity', 'line_total']);

        $posWithItems = $items->pluck('purchase_order_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->flip()
            ->all();

        $total = $this->zero();

        if ($items->isNotEmpty()) {
            $poItemIds = $items->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            $billedQuantities = $this->billedQuantitiesByPoItem($companyId, $poItemIds);

            foreach ($items as $item) {
                $qty = $this->normalizeDecimal($item->quantity);

                if (bccomp($qty, '0', self::SCALE) <= 0) {
                    continue;
                }

                $billedQty = $billedQuantities[(int) $item->id] ?? $this->zero();
                $unbilledQty = $this->maxZero(bcsub($qty, $billedQty, self::SCALE));

                if (bccomp($unbilledQty, '0', self::SCALE) <= 0) {
                    continue;
                }

                $lineTotal = $this->normalizeDecimal($item->line_total);
                $unbilledLine = bccomp($billedQty, '0', self::SCALE) === 0
                    ? $lineTotal
                    : bcmul(bcdiv($lineTotal, $qty, self::SCALE), $unbilledQty, self::SCALE);

                $baseUnbilled = bcmul($unbilledLine, $poRates[(int) $item->purchase_order_id], self::SCALE);
                $total = bcadd($total, $baseUnbilled, self::SCALE);
            }
        }

        // Header-only POs subtract posted supplier bills linked via purchase_order_id.
        $headerOnlyPoIds = [];

        foreach ($pos as $po) {
            if (! isset($posWithItems[(int) $po->id])) {
                $headerOnlyPoIds[] = (int) $po->id;
            }
        }

        if ($headerOnlyPoIds !== []) {
            $billedByPo = $this->billedTotalsByPo($companyId, $headerOnlyPoIds);

            foreach ($pos as $po) {
                $poId = (int) $po->id;

                if (! in_array($poId, $headerOnlyPoIds, true)) {
                    continue;
                }

                $poBase = $po->base_grand_total !== null
                    ? $this->normalizeDecimal($po->base_grand_total)
                    : bcmul($this->normalizeDecimal($po->grand_total), $poRates[$poId], self::SCALE);
                $billed = $billedByPo[$poId] ?? $this->zero();
                $total = bcadd($total, $this->maxZero(bcsub($poBase, $billed, self::SCALE)), self::SCALE);
            }
        }

        return $total;
    }

    /**
     * @param  list<int>  $prItemIds
     * @return array<int, string>
     */
    private function linkedPoQuantitiesByPrItem(int $companyId, array $prItemIds, ?int $excludePurchaseOrderId): array
    {
        $query = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_order_items.purchase_request_item_id', $prItemIds)
            ->whereIn('purchase_orders.status', self::PR_COVERING_PO_STATUSES)
            ->when(
                $excludePurchaseOrderId !== null,
                static fn ($builder) => $builder->where('purchase_orders.id', '!=', $excludePurchaseOrderId),
            );

        CompanyQueryScope::applyColumn($query, 'purchase_orders.company_id', $companyId);

        $rows = $query
            ->groupBy('purchase_order_items.purchase_request_item_id')
            ->selectRaw('purchase_order_items.purchase_request_item_id as pr_item_id, COALESCE(SUM(purchase_order_items.quantity), 0) as total_qty')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->pr_item_id] = $this->normalizeDecimal($row->total_qty);
        }

        return $map;
    }

    /**
     * @param  list<int>  $prItemIds
     * @return array<int, string>
     */
    private function linkedPoQuantitiesForSinglePo(int $purchaseOrderId, array $prItemIds): array
    {
        $rows = DB::table('purchase_order_items')
            ->where('purchase_order_id', $purchaseOrderId)
            ->whereIn('purchase_request_item_id', $prItemIds)
            ->groupBy('purchase_request_item_id')
            ->selectRaw('purchase_request_item_id as pr_item_id, COALESCE(SUM(quantity), 0) as total_qty')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->pr_item_id] = $this->normalizeDecimal($row->total_qty);
        }

        return $map;
    }

    /**
     * @param  list<int>  $poItemIds
     * @return array<int, string>
     */
    private function billedQuantitiesByPoItem(int $companyId, array $poItemIds): array
    {
        $query = DB::table('supplier_bill_items')
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->whereIn('supplier_bill_items.purchase_order_item_id', $poItemIds)
            ->whereIn('supplier_bills.status', self::BILLED_SUPPLIER_BILL_STATUSES);

        CompanyQueryScope::applyColumn($query, 'supplier_bills.company_id', $companyId);

        $rows = $query
            ->groupBy('supplier_bill_items.purchase_order_item_id')
            ->selectRaw('supplier_bill_items.purchase_order_item_id as po_item_id, COALESCE(SUM(supplier_bill_items.quantity), 0) as total_qty')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->po_item_id] = $this->normalizeDecimal($row->total_qty);
        }

        return $map;
    }

    /**
     * @param  list<int>  $poIds
     * @return array<int, string>
     */
    private function billedTotalsByPo(int $companyId, array $poIds): array
    {
        $query = DB::table('supplier_bills')
            ->whereIn('purchase_order_id', $poIds)
            ->whereIn('status', self::BILLED_SUPPLIER_BILL_STATUSES);

        CompanyQueryScope::applyColumn($query, 'supplier_bills.company_id', $companyId);

        $rows = $query
            ->groupBy('purchase_order_id')
            ->selectRaw('purchase_order_id, COALESCE(SUM(COALESCE(base_grand_total, grand_total)), 0) as total_billed')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->purchase_order_id] = $this->normalizeDecimal($row->total_billed);
        }

        return $map;
    }

    /**
     * @return array{
     *     branch_id: int|null,
     *     department_id: int|null,
     *     date: string,
     *     candidate_lines: list<array{account_id?: int|null, purchase_request_item_id?: int|null, quantity?: string|null, amount: string}>,
     *     exclude_purchase_request_id: int|null,
     *     exclude_purchase_order_id: int|null,
     * }
     */
    private function buildDocumentContext(PurchaseRequest|PurchaseOrder $document): array
    {
        if ($document instanceof PurchaseRequest) {
            $document->loadMissing('items');
            $candidateLines = [];

            /** @var PurchaseRequestItem $item */
            foreach ($document->items as $item) {
                $amount = $item->estimated_total !== null
                    ? $this->normalizeDecimal($item->estimated_total)
                    : bcmul(
                        $this->normalizeDecimal($item->quantity),
                        $this->normalizeDecimal($item->estimated_unit_price ?? 0),
                        self::SCALE,
                    );
                $candidateLines[] = ['amount' => $amount];
            }

            if ($candidateLines === [] && $document->estimated_amount !== null) {
                $candidateLines[] = ['amount' => $this->normalizeDecimal($document->estimated_amount)];
            }

            return [
                'branch_id' => $document->branch_id,
                'department_id' => $document->department_id,
                'date' => Carbon::parse($document->request_date)->format('Y-m-d'),
                'candidate_lines' => $candidateLines,
                'exclude_purchase_request_id' => $document->id,
                'exclude_purchase_order_id' => null,
            ];
        }

        $document->loadMissing(['items', 'warehouse']);
        $rate = $this->normalizeDecimal($document->exchange_rate ?? 0);
        $exchangeRate = bccomp($rate, '0', self::SCALE) > 0 ? $rate : '1.000000';
        $candidateLines = [];

        /** @var PurchaseOrderItem $item */
        foreach ($document->items as $item) {
            $candidateLines[] = [
                'purchase_request_item_id' => $item->purchase_request_item_id,
                'quantity' => $this->normalizeDecimal($item->quantity),
                'amount' => bcmul($this->normalizeDecimal($item->line_total), $exchangeRate, self::SCALE),
            ];
        }

        if ($candidateLines === []) {
            $fallback = $document->base_grand_total !== null
                ? $this->normalizeDecimal($document->base_grand_total)
                : bcmul($this->normalizeDecimal($document->grand_total), $exchangeRate, self::SCALE);
            $candidateLines[] = ['amount' => $fallback];
        }

        return [
            'branch_id' => $document->warehouse->branch_id,
            'department_id' => null,
            'date' => Carbon::parse($document->order_date)->format('Y-m-d'),
            'candidate_lines' => $candidateLines,
            'exclude_purchase_request_id' => null,
            'exclude_purchase_order_id' => $document->id,
        ];
    }

    private function resolveDocumentCompanyId(PurchaseRequest|PurchaseOrder $document): ?int
    {
        if ($document->company_id !== null) {
            return (int) $document->company_id;
        }

        $resolved = $document::resolveCompanyIdFor($document);

        return $resolved !== null ? (int) $resolved : null;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $ranges
     * @return list<array{0: string, 1: string}>
     */
    private function mergeDateRanges(array $ranges): array
    {
        if ($ranges === []) {
            return [];
        }

        usort($ranges, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

        $merged = [$ranges[0]];

        foreach (array_slice($ranges, 1) as [$start, $end]) {
            $lastIndex = count($merged) - 1;
            $lastEnd = $merged[$lastIndex][1];

            if ($start <= $lastEnd) {
                if ($end > $lastEnd) {
                    $merged[$lastIndex][1] = $end;
                }

                continue;
            }

            $merged[] = [$start, $end];
        }

        return $merged;
    }

    private function zero(): string
    {
        return '0.' . str_repeat('0', self::SCALE);
    }

    private function maxZero(string $value): string
    {
        return bccomp($value, '0', self::SCALE) < 0 ? $this->zero() : $value;
    }

    private function normalizeDecimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return $this->zero();
        }

        $string = trim((string) $value);

        if (preg_match('/\A-?\d+(?:\.\d+)?\z/', $string) === 1) {
            return bcadd($string, '0', self::SCALE);
        }

        return bcadd(sprintf('%.' . self::SCALE . 'F', (float) $value), '0', self::SCALE);
    }

    private function round2(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        $rounded = bcadd($abs, '0.005', 2);

        return ($negative && bccomp($rounded, '0.00', 2) !== 0 ? '-' : '') . $rounded;
    }

    private function utilizationPercent(string $utilized, string $budget): string
    {
        if (bccomp($budget, '0', self::SCALE) <= 0) {
            return '0.00';
        }

        $percent = bcmul(bcdiv($utilized, $budget, 8), '100', 8);

        return $this->round2($percent);
    }
}
