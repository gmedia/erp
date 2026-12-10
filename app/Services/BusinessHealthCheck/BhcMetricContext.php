<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\Actions\Reports\Concerns\AgingReportBoundaries;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Models\Asset;
use App\Models\JournalEntry;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Konteks metrik BHC (BHC-PR1, #1196): SATU query agregat pada journal_entry_lines + journal_entries
 * (posted) + accounts, terfilter ketat `company_id` & `branch_id`. Semua nilai dibaca sebagai string
 * DECIMAL dan dihitung dengan BCMath (tanpa float). Sengaja TIDAK memanggil `*ReportAction` (ber-float
 * dan/atau FormRequest). Jurnal `closing` dikecualikan dari mutasi laba rugi dan arus kas.
 */
final class BhcMetricContext
{
    use AgingReportBoundaries;

    private const ZERO = '0.00';

    public function __construct(
        private readonly BhcOperationalMetricsQuery $operations = new BhcOperationalMetricsQuery,
        private readonly BhcWorkforceMetricsQuery $workforce = new BhcWorkforceMetricsQuery,
        private readonly BhcComplianceMetricsQuery $compliance = new BhcComplianceMetricsQuery,
    ) {}

    public function build(
        int $companyId,
        ?int $branchId,
        string $periodStart,
        string $periodEnd,
        ?string $comparisonStart = null,
        ?string $comparisonEnd = null,
    ): BhcMetricSnapshot {
        $rows = $this->ledgerRows($companyId, $branchId, $periodStart, $periodEnd, $comparisonStart, $comparisonEnd);
        $remap = $this->comparisonRemap($rows);
        $t = array_fill_keys([
            'cash', 'ca', 'assets', 'openAssets', 'cl', 'liab', 'eqNet', 'pnlNet', 'rev', 'cogs', 'exp', 'dep', 'pay',
            'cashIn', 'cashOut', 'cRev', 'cCogs', 'cExp', 'cCash', 'out90', 'pv',
        ], self::ZERO);

        $tbDifference = self::ZERO;
        foreach ($rows as $r) {
            $tbDifference = bcadd($tbDifference, (string) $r->end_net, 2);
            $this->classifyBalances($t, $r);
            $this->classifyPeriod($t, $r);
            $this->classifyComparison($t, $r, $remap[(int) $r->account_id] ?? null);
        }

        $net = bcsub($t['rev'], $t['exp'], 2);
        $hasComparison = $comparisonStart !== null && $comparisonEnd !== null;
        $cutoff = CarbonImmutable::parse($periodEnd)->subDays(30)->toDateString();
        $ar = $this->openItems('customer_invoices', ['sent', 'partially_paid', 'overdue', 'paid'], $companyId, $branchId, $periodEnd, $cutoff);
        $ap = $this->openItems('supplier_bills', ['confirmed', 'partially_paid', 'overdue', 'paid'], $companyId, $branchId, $periodEnd, $cutoff);
        [$cashTotal, $cashReconciled] = $this->bankCoverage($companyId, $branchId, $periodStart, $periodEnd);
        [$fixedGross, $fixedNet] = $this->fixedAssets($companyId, $branchId);

        return new BhcMetricSnapshot(
            companyId: $companyId,
            branchId: $branchId,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            hasLedgerData: $rows !== [],
            cash: $t['cash'],
            currentAssets: $t['ca'],
            totalAssets: $t['assets'],
            openingTotalAssets: $t['openAssets'],
            averageTotalAssets: BcMath::round(bcdiv(bcadd($t['assets'], $t['openAssets'], 2), '2', 4), 2),
            currentLiabilities: $t['cl'],
            totalLiabilities: $t['liab'],
            equity: $branchId === null ? bcmul(bcadd($t['eqNet'], $t['pnlNet'], 2), '-1', 2) : null,
            revenue: $t['rev'],
            cogs: $t['cogs'],
            operatingExpense: bcsub($t['exp'], $t['cogs'], 2),
            depreciationExpense: $t['dep'],
            payrollExpense: $t['pay'],
            netIncome: $net,
            cashInflow: $t['cashIn'],
            cashOutflow: $t['cashOut'],
            hasComparison: $hasComparison,
            comparisonRevenue: $t['cRev'],
            comparisonCogs: $t['cCogs'],
            comparisonNetIncome: bcsub($t['cRev'], $t['cExp'], 2),
            comparisonNetCashFlow: $t['cCash'],
            cashOutflow90Days: $t['out90'],
            averageDailyCashOutflow: BcMath::round(bcdiv($t['out90'], '90', 4), 2),
            receivablesTotal: $ar[0],
            receivablesOverdue30: $ar[1],
            payablesTotal: $ap[0],
            payablesOverdue30: $ap[1],
            activeEmployees: $this->activeEmployees($companyId, $branchId),
            previousMonthClosed: $this->previousMonthClosed($companyId, $periodEnd),
            cashAccountsTotal: $cashTotal,
            cashAccountsReconciled: $cashReconciled,
            fixedAssetsGrossCost: $fixedGross,
            fixedAssetsNetBookValue: $fixedNet,
            budgetRevenueTarget: $branchId === null ? $this->budgetRevenueTarget($companyId, $periodStart, $periodEnd) : null,
            operations: $this->operations->build($companyId, $branchId, $periodStart, $periodEnd, $t['pv']),
            workforce: $this->workforce->build($companyId, $branchId, $periodStart, $periodEnd),
            compliance: $this->compliance->build($companyId, $branchId, $periodStart, $periodEnd, $branchId === null ? $tbDifference : null),
        );
    }

    /**
     * Aset tetap in-service (paritas laporan nilai buku): perolehan bruto IDR dasar dan nilai buku bersih.
     *
     * @return array{0: string, 1: string}
     */
    private function fixedAssets(int $companyId, ?int $branchId): array
    {
        $row = DB::table('assets as at')
            ->join('branches as b', 'b.id', '=', 'at.branch_id')
            ->where('b.company_id', $companyId)
            ->where(fn ($q) => $q->where('at.company_id', $companyId)->orWhereNull('at.company_id'))
            ->when($branchId !== null, fn ($q) => $q->where('at.branch_id', $branchId))
            ->whereNull('at.deleted_at')
            ->whereIn('at.status', Asset::IN_SERVICE_STATUSES)
            ->selectRaw(
                'COALESCE(SUM(COALESCE(at.base_purchase_cost, at.purchase_cost * COALESCE(at.exchange_rate, 1))), 0) AS gross,
                COALESCE(SUM(COALESCE(at.book_value, at.purchase_cost) * COALESCE(at.exchange_rate, 1)), 0) AS net',
            )
            ->first();

        return [BcMath::round((string) $row?->gross, 2), BcMath::round((string) $row?->net, 2)];
    }

    /**
     * Total alokasi pendapatan pada Budget aktif (approved/locked) milik perusahaan ini yang beririsan dengan periode,
     * diprorata per irisan hari kalender (BudgetLine melewati batas periode hanya dihitung sebesar irisannya); null
     * bila tidak ada. `budgets` tidak punya `company_id`, sehingga perusahaan diturunkan dari pembuat (`created_by`)
     * dengan aturan yang sama dengan CompanyScopeResolver: employment aktif terawal, fallback perusahaan default.
     * Budget tidak memiliki cakupan cabang, sehingga hanya dipakai pada laporan tingkat perusahaan.
     */
    private function budgetRevenueTarget(int $companyId, string $start, string $end): ?string
    {
        $creatorCompany = 'COALESCE(
            (SELECT COALESCE(e.company_id, br.company_id)
               FROM employees emp
               JOIN employments e ON e.employee_id = emp.id AND e.is_current = 1
               LEFT JOIN branches br ON br.id = e.branch_id
              WHERE emp.user_id = bu.created_by
              ORDER BY e.id ASC
              LIMIT 1),
            ?
        ) = ?';

        $lines = DB::table('budget_lines as bl')
            ->join('budgets as bu', 'bu.id', '=', 'bl.budget_id')
            ->join('accounts as a', 'a.id', '=', 'bl.account_id')
            ->whereRaw($creatorCompany, [JournalEntry::defaultCompanyId(), $companyId])
            ->whereIn('bu.status', ['approved', 'locked'])
            ->whereIn('bu.budget_type', ['operational', 'revenue'])
            ->where('a.type', 'revenue')
            ->where('bl.period_start', '<=', $end)
            ->where('bl.period_end', '>=', $start)
            ->get(['bl.allocated_amount', 'bl.period_start', 'bl.period_end']);

        $total = '0';
        foreach ($lines as $line) {
            $lineStart = CarbonImmutable::parse((string) $line->period_start)->startOfDay();
            $lineEnd = CarbonImmutable::parse((string) $line->period_end)->startOfDay();
            $lineDays = $this->inclusiveDays($lineStart, $lineEnd);
            $overlapDays = $this->inclusiveDays(
                $lineStart->max(CarbonImmutable::parse($start)->startOfDay()),
                $lineEnd->min(CarbonImmutable::parse($end)->startOfDay()),
            );
            if ($lineDays < 1 || $overlapDays < 1) {
                continue;
            }

            $total = bcadd($total, bcdiv(bcmul((string) $line->allocated_amount, (string) $overlapDays, 8), (string) $lineDays, 8), 8);
        }

        return bccomp($total, '0', 8) > 0 ? BcMath::round($total, 2) : null;
    }

    private function inclusiveDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $diff = $from->toDateTimeImmutable()->diff($to->toDateTimeImmutable());

        return $diff->invert === 1 ? 0 : ((int) $diff->days + 1);
    }

    /**
     * Satu-satunya query pada journal_entry_lines.
     *
     * @return list<stdClass>
     */
    private function ledgerRows(int $companyId, ?int $branchId, string $start, string $end, ?string $cs, ?string $ce): array
    {
        $since90 = CarbonImmutable::parse($end)->subDays(89)->toDateString();
        $cash = 'a.is_cash_flow = 1 AND je.journal_type <> \'closing\'';
        $pnl = 'je.journal_type <> \'closing\'';

        return DB::table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jel.account_id')
            ->where('je.status', 'posted')
            ->where('je.company_id', $companyId)
            ->when($branchId !== null, fn ($q) => $q->where('jel.branch_id', $branchId))
            ->where(fn ($q) => $q->whereNull('je.reference')->orWhere('je.reference', 'not like', 'OPENING-FY-%'))
            ->where('je.entry_date', '<=', $end)
            ->groupBy('a.id', 'a.code', 'a.type', 'a.sub_type', 'a.is_cash_flow', 'a.normal_balance')
            ->select(['a.id as account_id', 'a.code', 'a.type', 'a.sub_type', 'a.is_cash_flow'])
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN je.entry_date <= ? THEN jel.debit - jel.credit ELSE 0 END), 0) AS end_net,
                COALESCE(SUM(CASE WHEN je.entry_date < ? THEN jel.debit - jel.credit ELSE 0 END), 0) AS open_net,
                COALESCE(SUM(CASE WHEN {$pnl} AND je.entry_date BETWEEN ? AND ? THEN jel.debit ELSE 0 END), 0) AS cur_debit,
                COALESCE(SUM(CASE WHEN {$pnl} AND je.entry_date BETWEEN ? AND ? THEN jel.credit ELSE 0 END), 0) AS cur_credit,
                COALESCE(SUM(CASE WHEN {$pnl} AND je.entry_date BETWEEN ? AND ? THEN jel.debit ELSE 0 END), 0) AS cmp_debit,
                COALESCE(SUM(CASE WHEN {$pnl} AND je.entry_date BETWEEN ? AND ? THEN jel.credit ELSE 0 END), 0) AS cmp_credit,
                COALESCE(SUM(CASE WHEN {$cash} AND je.entry_date BETWEEN ? AND ? THEN jel.debit ELSE 0 END), 0) AS cash_in,
                COALESCE(SUM(CASE WHEN {$cash} AND je.entry_date BETWEEN ? AND ? THEN jel.credit ELSE 0 END), 0) AS cash_out,
                COALESCE(SUM(CASE WHEN {$cash} AND je.entry_date BETWEEN ? AND ? THEN jel.debit - jel.credit ELSE 0 END), 0) AS cmp_cash_net,
                COALESCE(SUM(CASE WHEN {$cash} AND je.entry_date BETWEEN ? AND ? THEN jel.credit ELSE 0 END), 0) AS out90",
                [$end, $start, $start, $end, $start, $end, $cs, $ce, $cs, $ce, $start, $end, $start, $end, $cs, $ce, $since90, $end],
            )
            ->get()
            ->all();
    }

    /**
     * Normalisasi lintas CoaVersion: akun periode pembanding dipetakan ke akun target via `account_mappings`.
     *
     * @param  list<stdClass>  $rows
     * @return array<int, array{code: string, type: string}>
     */
    private function comparisonRemap(array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if ($this->isPnl((string) $r->type) && (bccomp((string) $r->cmp_debit, '0', 2) !== 0 || bccomp((string) $r->cmp_credit, '0', 2) !== 0)) {
                $ids[] = (int) $r->account_id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $map = [];
        $targets = DB::table('account_mappings as m')
            ->join('accounts as t', 't.id', '=', 'm.target_account_id')
            ->whereIn('m.source_account_id', $ids)
            ->orderBy('m.id')
            ->get(['m.source_account_id', 't.code', 't.type']);
        foreach ($targets as $t) {
            $map[(int) $t->source_account_id] ??= ['code' => (string) $t->code, 'type' => (string) $t->type];
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $t
     */
    private function classifyBalances(array &$t, stdClass $r): void
    {
        $end = (string) $r->end_net;
        $open = (string) $r->open_net;
        $type = (string) $r->type;
        $isCash = (bool) $r->is_cash_flow && $type === 'asset';

        match (true) {
            $type === 'asset' => $this->addAll($t, ['assets' => $end, 'openAssets' => $open, 'cash' => $isCash ? $end : '0', 'ca' => $r->sub_type === 'current_asset' ? $end : '0']),
            $type === 'liability' => $this->addAll($t, ['liab' => bcmul($end, '-1', 2), 'cl' => $r->sub_type === 'current_liability' ? bcmul($end, '-1', 2) : '0']),
            $type === 'equity' => $this->addAll($t, ['eqNet' => $end]),
            default => $this->addAll($t, ['pnlNet' => $end]),
        };
    }

    /**
     * @param  array<string, string>  $t
     */
    private function classifyPeriod(array &$t, stdClass $r): void
    {
        $code = (string) $r->code;
        $this->addAll($t, ['cashIn' => (string) $r->cash_in, 'cashOut' => (string) $r->cash_out, 'out90' => (string) $r->out90]);

        if ($r->type === 'revenue') {
            $this->addAll($t, ['rev' => bcsub((string) $r->cur_credit, (string) $r->cur_debit, 2)]);
        } elseif ($r->type === 'expense') {
            $amount = bcsub((string) $r->cur_debit, (string) $r->cur_credit, 2);
            $this->addAll($t, [
                'exp' => $amount,
                'cogs' => str_starts_with($code, '51') ? $amount : '0',
                'dep' => $code === '53000' ? $amount : '0',
                'pay' => ($code >= '52100' && $code <= '52130') ? $amount : '0',
                'pv' => $code === '51200' ? $amount : '0',
            ]);
        }
    }

    /**
     * @param  array<string, string>  $t
     * @param  array{code: string, type: string}|null  $mapped
     */
    private function classifyComparison(array &$t, stdClass $r, ?array $mapped): void
    {
        $this->addAll($t, ['cCash' => (string) $r->cmp_cash_net]);
        $type = $mapped['type'] ?? (string) $r->type;
        $code = $mapped['code'] ?? (string) $r->code;

        if ($type === 'revenue') {
            $this->addAll($t, ['cRev' => bcsub((string) $r->cmp_credit, (string) $r->cmp_debit, 2)]);
        } elseif ($type === 'expense') {
            $amount = bcsub((string) $r->cmp_debit, (string) $r->cmp_credit, 2);
            $this->addAll($t, ['cExp' => $amount, 'cCogs' => str_starts_with($code, '51') ? $amount : '0']);
        }
    }

    /**
     * @param  array<string, string>  $t
     * @param  array<string, string>  $values
     */
    private function addAll(array &$t, array $values): void
    {
        foreach ($values as $key => $value) {
            $t[$key] = bcadd($t[$key], $value, 2);
        }
    }

    private function isPnl(string $type): bool
    {
        return $type === 'revenue' || $type === 'expense';
    }

    /**
     * Piutang/utang terbuka per tanggal `$end` dalam IDR dasar (paritas historis dengan laporan umur AR/AP):
     * sisa = total dokumen - credit note/pelunasan posted bertanggal <= `$end`, hanya yang sisanya > 0, sehingga
     * dokumen yang baru dilunasi setelah `$end` tetap terhitung terbuka. Porsi lewat jatuh tempo > 30 hari terpisah.
     *
     * @param  list<string>  $statuses
     * @return array{0: string, 1: string}
     */
    private function openItems(string $table, array $statuses, int $companyId, ?int $branchId, string $end, string $cutoff): array
    {
        $isAr = $table === 'customer_invoices';
        $alias = $isAr ? 'ci' : 'sb';
        $dateColumn = $isAr ? 'invoice_date' : 'bill_date';
        $due = $isAr ? $this->historicalArDueBaseSql($alias, $end) : $this->historicalApDueBaseSql($alias, $end);

        $row = DB::table("{$table} as {$alias}")
            ->where("{$alias}.company_id", $companyId)
            ->when($branchId !== null, fn ($q) => $q->where("{$alias}.branch_id", $branchId))
            ->whereIn("{$alias}.status", $statuses)
            ->where("{$alias}.{$dateColumn}", '<=', $end)
            ->whereRaw("{$due} > 0")
            ->selectRaw(
                "COALESCE(SUM({$due}), 0) AS total,
                COALESCE(SUM(CASE WHEN {$alias}.due_date < ? THEN {$due} ELSE 0 END), 0) AS overdue",
                [$cutoff],
            )
            ->first();

        return [BcMath::round((string) $row?->total, 2), BcMath::round((string) $row?->overdue, 2)];
    }

    private function activeEmployees(int $companyId, ?int $branchId): int
    {
        return DB::table('employments')
            ->where('company_id', $companyId)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->where('is_current', true)
            ->where('employment_status', 'active')
            ->distinct()
            ->count('employee_id');
    }

    private function previousMonthClosed(int $companyId, string $periodEnd): bool
    {
        $previous = CarbonImmutable::parse($periodEnd)->startOfMonth()->subMonth();

        $query = DB::table('period_closings as pc')
            ->join('fiscal_years as fy', 'fy.id', '=', 'pc.fiscal_year_id');
        // Baris legacy company_id NULL hanya berlaku untuk perusahaan default (tidak bocor ke perusahaan lain).
        CompanyQueryScope::applyColumn($query, 'pc.company_id', $companyId);

        return $query
            ->where('pc.status', 'closed')
            ->where(function ($q) use ($previous): void {
                $q->where(function ($monthly) use ($previous): void {
                    $monthly->where('pc.closing_type', 'monthly')
                        ->where('pc.period_year', $previous->year)
                        ->where('pc.period_month', $previous->month);
                })->orWhere(function ($annual) use ($previous): void {
                    $annual->where('pc.closing_type', 'annual')
                        ->where('fy.start_date', '<=', $previous->toDateString())
                        ->where('fy.end_date', '>=', $previous->endOfMonth()->toDateString());
                });
            })
            ->exists();
    }

    /**
     * Akun daun kas/bank aktif pada CoA tahun fiskal yang menaungi `$end` (fallback: CoA berstatus aktif).
     * Akun grup (yang punya anak) tidak dihitung, dan rekonsiliasi dibatasi pada himpunan akun yang sama
     * sehingga `reconciled <= total`.
     *
     * @return array{0: int, 1: int} total akun kas/bank dan yang sudah direkonsiliasi tuntas
     */
    private function bankCoverage(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $versionIds = $this->coaVersionIdsFor($end);
        $leafCash = fn ($q) => $q->whereIn('a.coa_version_id', $versionIds)
            ->where('a.is_cash_flow', true)
            ->where('a.type', 'asset')
            ->where('a.is_active', true)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parent_id = a.id)');

        $total = DB::table('accounts as a')
            ->tap($leafCash)
            ->distinct()
            ->count('a.code');

        $reconciled = DB::table('bank_reconciliations as br')
            ->join('branches as b', 'b.id', '=', 'br.branch_id')
            ->join('accounts as a', 'a.id', '=', 'br.account_id')
            ->tap($leafCash)
            ->where('b.company_id', $companyId)
            ->when($branchId !== null, fn ($q) => $q->where('br.branch_id', $branchId))
            ->where('br.status', 'completed')
            ->where('br.difference', 0)
            ->whereBetween('br.period_end', [$start, $end])
            ->distinct()
            ->count('a.code');

        return [$total, $reconciled];
    }

    /**
     * @return list<int>
     */
    private function coaVersionIdsFor(string $end): array
    {
        $fiscalYearId = DB::table('fiscal_years')
            ->where('start_date', '<=', $end)
            ->where('end_date', '>=', $end)
            ->orderByDesc('start_date')
            ->value('id');

        $ids = $fiscalYearId === null ? [] : DB::table('coa_versions')->where('fiscal_year_id', $fiscalYearId)->pluck('id')->all();
        if ($ids === []) {
            $ids = DB::table('coa_versions')->where('status', 'active')->pluck('id')->all();
        }

        return array_map('intval', $ids);
    }
}
