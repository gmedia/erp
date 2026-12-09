<?php

namespace App\Actions\AgingDashboard;

use App\Actions\Concerns\AssertsSingleCurrency;
use App\Actions\Reports\Concerns\AgingReportBoundaries;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class GetAgingDashboardDataAction
{
    use AgingReportBoundaries;
    use AssertsSingleCurrency;

    /**
     * Outstanding invoice statuses for AR.
     *
     * @var list<string>
     */
    private const AR_OUTSTANDING_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /**
     * Outstanding bill statuses for AP.
     *
     * @var list<string>
     */
    private const AP_OUTSTANDING_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

    /**
     * @return array{
     *     ar_summary: array{
     *         total_outstanding: float,
     *         current: float,
     *         "1_30": float,
     *         "31_60": float,
     *         "61_90": float,
     *         over_90: float,
     *         overdue_amount: float,
     *         overdue_percentage: float,
     *         invoice_count: int,
     *         overdue_count: int
     *     },
     *     ap_summary: array{
     *         total_outstanding: float,
     *         current: float,
     *         "1_30": float,
     *         "31_60": float,
     *         "61_90": float,
     *         over_90: float,
     *         overdue_amount: float,
     *         overdue_percentage: float,
     *         invoice_count: int,
     *         overdue_count: int
     *     },
     *     ar_buckets: array<int, array{label: string, amount: float, percentage: float}>,
     *     ap_buckets: array<int, array{label: string, amount: float, percentage: float}>,
     *     top_overdue_customers: array<int, array{
     *         customer_id: int,
     *         customer_name: string,
     *         outstanding_amount: float,
     *         overdue_amount: float,
     *         invoice_count: int,
     *         oldest_due_date: ?string,
     *         max_days_overdue: int,
     *     }>,
     *     top_overdue_suppliers: array<int, array{
     *         supplier_id: int,
     *         supplier_name: string,
     *         outstanding_amount: float,
     *         overdue_amount: float,
     *         bill_count: int,
     *         oldest_due_date: ?string,
     *         max_days_overdue: int,
     *     }>
     * }
     */
    public function execute(string $asOfDate, ?int $branchId = null, string $currencyMode = 'original', ?int $companyId = null): array
    {
        $asOf = Carbon::parse($asOfDate)->startOfDay();
        $asOfStr = $asOf->toDateString();
        $isBase = $currencyMode === 'base';

        $d1 = $asOf->copy()->subDays(1)->toDateString();
        $d30 = $asOf->copy()->subDays(30)->toDateString();
        $d31 = $asOf->copy()->subDays(31)->toDateString();
        $d60 = $asOf->copy()->subDays(60)->toDateString();
        $d61 = $asOf->copy()->subDays(61)->toDateString();
        $d90 = $asOf->copy()->subDays(90)->toDateString();

        // Mode original: guard satu mata uang tetap dijalankan persis seperti sebelumnya.
        if (! $isBase) {
            $this->guardHomogeneousCurrency(
                'customer_invoices',
                self::AR_OUTSTANDING_STATUSES,
                $branchId,
                'aging-dashboard:ar',
                $companyId,
            );
            $this->guardHomogeneousCurrency(
                'supplier_bills',
                self::AP_OUTSTANDING_STATUSES,
                $branchId,
                'aging-dashboard:ap',
                $companyId,
            );
        }

        $arRow = $this->aggregateBuckets(
            'customer_invoices',
            self::AR_OUTSTANDING_STATUSES,
            $branchId,
            $asOfStr,
            $d1,
            $d30,
            $d31,
            $d60,
            $d61,
            $d90,
            $isBase
                ? $this->historicalArDueBaseSql('ci', $asOfStr)
                : $this->historicalArDueSql('ci', $asOfStr),
            $companyId,
        );

        $apRow = $this->aggregateBuckets(
            'supplier_bills',
            self::AP_OUTSTANDING_STATUSES,
            $branchId,
            $asOfStr,
            $d1,
            $d30,
            $d31,
            $d60,
            $d61,
            $d90,
            $isBase
                ? $this->historicalApDueBaseSql('sb', $asOfStr)
                : $this->historicalApDueSql('sb', $asOfStr),
            $companyId,
        );

        $arSummary = $this->buildSummary($arRow);
        $apSummary = $this->buildSummary($apRow);

        return [
            'ar_summary' => $arSummary,
            'ap_summary' => $apSummary,
            'ar_buckets' => $this->buildBuckets($arSummary),
            'ap_buckets' => $this->buildBuckets($apSummary),
            'top_overdue_customers' => $this->topOverdueCustomers($branchId, $asOf, $isBase, $companyId),
            'top_overdue_suppliers' => $this->topOverdueSuppliers($branchId, $asOf, $isBase, $companyId),
        ];
    }

    /**
     * @param  list<string>  $statuses
     * @return object
     */
    private function aggregateBuckets(
        string $table,
        array $statuses,
        ?int $branchId,
        string $asOfStr,
        string $d1,
        string $d30,
        string $d31,
        string $d60,
        string $d61,
        string $d90,
        string $dueSql,
        ?int $companyId = null,
    ) {
        $alias = $table === 'customer_invoices' ? 'ci' : 'sb';
        $dateColumn = $table === 'customer_invoices' ? 'invoice_date' : 'bill_date';

        // Basis sama dengan laporan AR/AP: dokumen bertanggal <= as_of, sisa historis > 0.
        $query = DB::table("{$table} as {$alias}")
            ->whereIn("{$alias}.status", $statuses)
            ->whereDate("{$alias}.{$dateColumn}", '<=', $asOfStr)
            ->whereRaw('(' . $dueSql . ') > 0');

        if ($branchId !== null) {
            $query->where("{$alias}.branch_id", $branchId);
        }

        CompanyQueryScope::applyColumn($query, "{$alias}.company_id", $companyId);

        $due = $dueSql;
        $dueCol = "{$alias}.due_date";

        $row = $query->selectRaw(
            "COALESCE(SUM({$due}), 0) AS total_outstanding,
             COALESCE(SUM(CASE WHEN {$dueCol} >= ? THEN {$due} ELSE 0 END), 0) AS current_amount,
             COALESCE(SUM(CASE WHEN {$dueCol} BETWEEN ? AND ? THEN {$due} ELSE 0 END), 0) AS amount_1_30,
             COALESCE(SUM(CASE WHEN {$dueCol} BETWEEN ? AND ? THEN {$due} ELSE 0 END), 0) AS amount_31_60,
             COALESCE(SUM(CASE WHEN {$dueCol} BETWEEN ? AND ? THEN {$due} ELSE 0 END), 0) AS amount_61_90,
             COALESCE(SUM(CASE WHEN {$dueCol} < ? THEN {$due} ELSE 0 END), 0) AS amount_over_90,
             COALESCE(SUM(CASE WHEN {$dueCol} < ? THEN {$due} ELSE 0 END), 0) AS overdue_amount,
             COUNT(*) AS invoice_count,
             COALESCE(SUM(CASE WHEN {$dueCol} < ? THEN 1 ELSE 0 END), 0) AS overdue_count",
            [
                $asOfStr,
                $d30, $d1,
                $d60, $d31,
                $d90, $d61,
                $d90,
                $asOfStr,
                $asOfStr,
            ]
        )->first();

        return $row ?? (object) [
            'total_outstanding' => 0,
            'current_amount' => 0,
            'amount_1_30' => 0,
            'amount_31_60' => 0,
            'amount_61_90' => 0,
            'amount_over_90' => 0,
            'overdue_amount' => 0,
            'invoice_count' => 0,
            'overdue_count' => 0,
        ];
    }

    /**
     * @return array{
     *     total_outstanding: float,
     *     current: float,
     *     "1_30": float,
     *     "31_60": float,
     *     "61_90": float,
     *     over_90: float,
     *     overdue_amount: float,
     *     overdue_percentage: float,
     *     invoice_count: int,
     *     overdue_count: int
     * }
     */
    private function buildSummary(object $row): array
    {
        $total = (float) ($row->total_outstanding ?? 0);
        $overdue = (float) ($row->overdue_amount ?? 0);
        $percentage = $total > 0 ? ($overdue / $total) * 100 : 0.0;

        return [
            'total_outstanding' => round($total, 2),
            'current' => round((float) ($row->current_amount ?? 0), 2),
            '1_30' => round((float) ($row->amount_1_30 ?? 0), 2),
            '31_60' => round((float) ($row->amount_31_60 ?? 0), 2),
            '61_90' => round((float) ($row->amount_61_90 ?? 0), 2),
            'over_90' => round((float) ($row->amount_over_90 ?? 0), 2),
            'overdue_amount' => round($overdue, 2),
            'overdue_percentage' => round($percentage, 2),
            'invoice_count' => (int) ($row->invoice_count ?? 0),
            'overdue_count' => (int) ($row->overdue_count ?? 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<int, array{label: string, amount: float, percentage: float}>
     */
    private function buildBuckets(array $summary): array
    {
        $total = (float) $summary['total_outstanding'];

        $entries = [
            ['label' => 'Current', 'amount' => (float) $summary['current']],
            ['label' => '1-30 Days', 'amount' => (float) $summary['1_30']],
            ['label' => '31-60 Days', 'amount' => (float) $summary['31_60']],
            ['label' => '61-90 Days', 'amount' => (float) $summary['61_90']],
            ['label' => 'Over 90 Days', 'amount' => (float) $summary['over_90']],
        ];

        return array_map(function (array $entry) use ($total): array {
            $percentage = $total > 0 ? ($entry['amount'] / $total) * 100 : 0.0;

            return [
                'label' => $entry['label'],
                'amount' => round($entry['amount'], 2),
                'percentage' => round($percentage, 2),
            ];
        }, $entries);
    }

    /**
     * @return array<int, array{
     *     customer_id: int,
     *     customer_name: string,
     *     outstanding_amount: float,
     *     overdue_amount: float,
     *     invoice_count: int,
     *     oldest_due_date: ?string,
     *     max_days_overdue: int,
     * }>
     */
    private function topOverdueCustomers(?int $branchId, Carbon $asOf, bool $isBase = false, ?int $companyId = null): array
    {
        return $this->topOverduePartners('customer', $branchId, $asOf, $isBase, $companyId);
    }

    /**
     * @return array<int, array{
     *     supplier_id: int,
     *     supplier_name: string,
     *     outstanding_amount: float,
     *     overdue_amount: float,
     *     bill_count: int,
     *     oldest_due_date: ?string,
     *     max_days_overdue: int,
     * }>
     */
    private function topOverdueSuppliers(?int $branchId, Carbon $asOf, bool $isBase = false, ?int $companyId = null): array
    {
        return $this->topOverduePartners('supplier', $branchId, $asOf, $isBase, $companyId);
    }

    /**
     * @param  'customer'|'supplier'  $type
     * @return array<int, array<string, mixed>>
     */
    private function topOverduePartners(string $type, ?int $branchId, Carbon $asOf, bool $isBase = false, ?int $companyId = null): array
    {
        $asOfStr = $asOf->toDateString();

        if ($type === 'customer') {
            $statuses = self::AR_OUTSTANDING_STATUSES;
            $table = 'customer_invoices';
            $tableAlias = 'ci';
            $partnerTable = 'customers';
            $partnerAlias = 'c';
            $partnerFk = 'customer_id';
            $partnerNameCol = 'customer_name';
            $countCol = 'invoice_count';
        } else {
            $statuses = self::AP_OUTSTANDING_STATUSES;
            $table = 'supplier_bills';
            $tableAlias = 'sb';
            $partnerTable = 'suppliers';
            $partnerAlias = 's';
            $partnerFk = 'supplier_id';
            $partnerNameCol = 'supplier_name';
            $countCol = 'bill_count';
        }

        $dateColumn = $type === 'customer' ? 'invoice_date' : 'bill_date';
        $dueSql = match (true) {
            $type === 'customer' && $isBase => $this->historicalArDueBaseSql($tableAlias, $asOfStr),
            $type === 'customer' => $this->historicalArDueSql($tableAlias, $asOfStr),
            $isBase => $this->historicalApDueBaseSql($tableAlias, $asOfStr),
            default => $this->historicalApDueSql($tableAlias, $asOfStr),
        };

        // Per-document due amount is computed in a derived table first. The due SQL holds
        // correlated subqueries on {$tableAlias}.id; aggregating it directly under GROUP BY
        // partner is rejected by MariaDB with ONLY_FULL_GROUP_BY (1055), so production 500s.
        $documents = DB::table("{$table} as {$tableAlias}")
            ->join("{$partnerTable} as {$partnerAlias}", "{$partnerAlias}.id", '=', "{$tableAlias}.{$partnerFk}")
            ->whereIn("{$tableAlias}.status", $statuses)
            ->whereDate("{$tableAlias}.{$dateColumn}", '<=', $asOfStr)
            ->whereRaw('(' . $dueSql . ') > 0')
            ->selectRaw(
                "{$tableAlias}.{$partnerFk} AS partner_id,
                 {$partnerAlias}.name AS partner_name,
                 {$tableAlias}.due_date AS due_date,
                 {$dueSql} AS due_amount"
            );

        if ($branchId !== null) {
            $documents->where("{$tableAlias}.branch_id", $branchId);
        }

        CompanyQueryScope::applyColumn($documents, "{$tableAlias}.company_id", $companyId);

        $overdueCase = 'CASE WHEN d.due_date < ? THEN d.due_amount ELSE 0 END';

        $rows = DB::query()
            ->fromSub($documents, 'd')
            ->groupBy('d.partner_id', 'd.partner_name')
            ->selectRaw(
                "d.partner_id AS {$partnerFk},
                 d.partner_name AS {$partnerNameCol},
                 COALESCE(SUM(d.due_amount), 0) AS outstanding_amount,
                 COALESCE(SUM({$overdueCase}), 0) AS overdue_amount,
                 COUNT(*) AS {$countCol},
                 MIN(d.due_date) AS oldest_due_date",
                [$asOfStr]
            )
            ->havingRaw("SUM({$overdueCase}) > 0", [$asOfStr])
            ->orderByDesc('overdue_amount')
            ->orderByDesc('outstanding_amount')
            ->limit(10)
            ->get();

        return $rows->map(function ($row) use ($asOf, $partnerFk, $partnerNameCol, $countCol): array {
            $oldest = $row->oldest_due_date ? Carbon::parse($row->oldest_due_date) : null;
            $maxDaysOverdue = $oldest && $oldest->lt($asOf)
                ? (int) $oldest->diffInDays($asOf)
                : 0;

            return [
                $partnerFk => (int) $row->{$partnerFk},
                $partnerNameCol => (string) $row->{$partnerNameCol},
                'outstanding_amount' => round((float) $row->outstanding_amount, 2),
                'overdue_amount' => round((float) $row->overdue_amount, 2),
                $countCol => (int) $row->{$countCol},
                'oldest_due_date' => $oldest?->toDateString(),
                'max_days_overdue' => $maxDaysOverdue,
            ];
        })->all();
    }

    /**
     * @param  list<string>  $statuses
     */
    private function guardHomogeneousCurrency(
        string $table,
        array $statuses,
        ?int $branchId,
        string $context,
        ?int $companyId = null,
    ): void {
        $query = DB::table($table)->whereIn('status', $statuses);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        CompanyQueryScope::applyColumn($query, $table . '.company_id', $companyId);

        $this->assertSingleCurrency($query, $context);
    }
}
