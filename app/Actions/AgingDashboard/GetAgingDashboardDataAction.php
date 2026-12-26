<?php

namespace App\Actions\AgingDashboard;

use App\Actions\Concerns\AssertsSingleCurrency;
use App\Actions\Reports\Concerns\AgingReportBoundaries;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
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
     * Default (`includeAr: null` / `includeAp: null` atau `true`) menghitung kedua sisi
     * persis seperti perilaku lama sehingga semua pemanggil lama tidak berubah.
     *
     * Bila `includeAr === false`: seluruh query AR (termasuk guard mata uang, agregat bucket,
     * dan top overdue customers) dilewati. Bagian AR tetap dikembalikan dalam bentuk yang valid
     * untuk UI/tools: `ar_summary` berisi semua key numerik bernilai 0 (float untuk nominal/persen,
     * int untuk count), `ar_buckets` tetap berisi 5 entri bucket standar dengan amount/percentage
     * 0.0 (bukan array kosong), dan `top_overdue_customers` berupa array kosong `[]`.
     * Hal yang sama berlaku untuk `includeAp === false` pada `ap_summary`, `ap_buckets`,
     * dan `top_overdue_suppliers` (`[]`).
     *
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
     *         "over_90": float,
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
    public function execute(
        string $asOfDate,
        ?int $branchId = null,
        string $currencyMode = 'original',
        ?int $companyId = null,
        ?bool $includeAr = null,
        ?bool $includeAp = null,
    ): array {
        $runAr = $includeAr !== false;
        $runAp = $includeAp !== false;

        $asOf = Carbon::parse($asOfDate)->startOfDay();
        $asOfStr = $asOf->toDateString();
        $isBase = $currencyMode === 'base';

        $d1 = $asOf->copy()->subDays(1)->toDateString();
        $d30 = $asOf->copy()->subDays(30)->toDateString();
        $d31 = $asOf->copy()->subDays(31)->toDateString();
        $d60 = $asOf->copy()->subDays(60)->toDateString();
        $d61 = $asOf->copy()->subDays(61)->toDateString();
        $d90 = $asOf->copy()->subDays(90)->toDateString();

        $emptyRow = $this->emptyBucketRow();

        // Mode original: guard satu mata uang hanya dijalankan untuk sisi yang dihitung.
        if (! $isBase) {
            if ($runAr) {
                $this->guardHomogeneousCurrency(
                    'customer_invoices',
                    self::AR_OUTSTANDING_STATUSES,
                    $branchId,
                    'aging-dashboard:ar',
                    $companyId,
                );
            }

            if ($runAp) {
                $this->guardHomogeneousCurrency(
                    'supplier_bills',
                    self::AP_OUTSTANDING_STATUSES,
                    $branchId,
                    'aging-dashboard:ap',
                    $companyId,
                );
            }
        }

        $arRow = $runAr
            ? $this->aggregateBuckets('customer_invoices', $branchId, $asOfStr, $d1, $d30, $d31, $d60, $d61, $d90, $isBase, $companyId)
            : $emptyRow;
        $apRow = $runAp
            ? $this->aggregateBuckets('supplier_bills', $branchId, $asOfStr, $d1, $d30, $d31, $d60, $d61, $d90, $isBase, $companyId)
            : $emptyRow;

        $arSummary = $this->buildSummary($arRow);
        $apSummary = $this->buildSummary($apRow);

        return [
            'ar_summary' => $arSummary,
            'ap_summary' => $apSummary,
            'ar_buckets' => $this->buildBuckets($arSummary),
            'ap_buckets' => $this->buildBuckets($apSummary),
            'top_overdue_customers' => $runAr
                ? $this->topOverduePartners('customer', $branchId, $asOf, $isBase, $companyId)
                : [],
            'top_overdue_suppliers' => $runAp
                ? $this->topOverduePartners('supplier', $branchId, $asOf, $isBase, $companyId)
                : [],
        ];
    }

    /**
     * @return object{
     *     total_outstanding: int|float|string,
     *     current_amount: int|float|string,
     *     amount_1_30: int|float|string,
     *     amount_31_60: int|float|string,
     *     amount_61_90: int|float|string,
     *     amount_over_90: int|float|string,
     *     overdue_amount: int|float|string,
     *     invoice_count: int,
     *     overdue_count: int
     * }
     */
    private function emptyBucketRow(): object
    {
        return (object) [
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
     * Membangun derived table per dokumen dengan kolom `partner_id`, `due_date`, dan satu nilai
     * `due_amount` yang dihitung dari komponen yang sudah dipre-agregasi (tanpa subquery
     * berkorelasi yang diulang di setiap CASE bucket).
     */
    private function perDocumentDueQuery(string $type, string $asOfStr, bool $isBase): Builder
    {
        if ($type === 'customer') {
            $alias = 'ci';
            $query = DB::table('customer_invoices as ci');
            $this->joinHistoricalArComponents($query, $alias, $asOfStr, 'dash_ar_');
            $dueSql = $this->joinedArDueSql($alias, 'dash_ar_', $isBase);
            $statuses = self::AR_OUTSTANDING_STATUSES;
            $dateColumn = 'ci.invoice_date';
            $partnerSelect = 'ci.customer_id as partner_id';
            $branchCol = 'ci.branch_id';
            $companyCol = 'ci.company_id';
        } else {
            $alias = 'sb';
            $query = DB::table('supplier_bills as sb');
            $this->joinHistoricalApPaidComponent($query, $alias, $asOfStr, 'dash_ap_');
            $dueSql = $this->joinedApDueSql($alias, 'dash_ap_', $isBase);
            $statuses = self::AP_OUTSTANDING_STATUSES;
            $dateColumn = 'sb.bill_date';
            $partnerSelect = 'sb.supplier_id as partner_id';
            $branchCol = 'sb.branch_id';
            $companyCol = 'sb.company_id';
        }

        $query->whereIn("{$alias}.status", $statuses)
            ->whereDate($dateColumn, '<=', $asOfStr)
            ->selectRaw("{$partnerSelect}, {$alias}.due_date as due_date, {$dueSql} as due_amount");

        return $query;
    }

    private function applyDocumentScope(Builder $query, string $type, ?int $branchId, ?int $companyId): void
    {
        $prefix = $type === 'customer' ? 'ci' : 'sb';

        if ($branchId !== null) {
            $query->where("{$prefix}.branch_id", $branchId);
        }

        CompanyQueryScope::applyColumn($query, "{$prefix}.company_id", $companyId);
    }

    private function aggregateBuckets(
        string $table,
        ?int $branchId,
        string $asOfStr,
        string $d1,
        string $d30,
        string $d31,
        string $d60,
        string $d61,
        string $d90,
        bool $isBase,
        ?int $companyId = null,
    ): object {
        $type = $table === 'customer_invoices' ? 'customer' : 'supplier';
        $documents = $this->perDocumentDueQuery($type, $asOfStr, $isBase);
        $this->applyDocumentScope($documents, $type, $branchId, $companyId);

        // Agregat di atas derived table per dokumen: setiap kolom CASE hanya membaca due_amount
        // yang sudah dihitung sekali per dokumen (basis sama: sisa historis > 0).
        $row = DB::query()
            ->fromSub($documents, 'd')
            ->where('d.due_amount', '>', 0)
            ->selectRaw(
                'COALESCE(SUM(d.due_amount), 0) AS total_outstanding,
                 COALESCE(SUM(CASE WHEN d.due_date >= ? THEN d.due_amount ELSE 0 END), 0) AS current_amount,
                 COALESCE(SUM(CASE WHEN d.due_date BETWEEN ? AND ? THEN d.due_amount ELSE 0 END), 0) AS amount_1_30,
                 COALESCE(SUM(CASE WHEN d.due_date BETWEEN ? AND ? THEN d.due_amount ELSE 0 END), 0) AS amount_31_60,
                 COALESCE(SUM(CASE WHEN d.due_date BETWEEN ? AND ? THEN d.due_amount ELSE 0 END), 0) AS amount_61_90,
                 COALESCE(SUM(CASE WHEN d.due_date < ? THEN d.due_amount ELSE 0 END), 0) AS amount_over_90,
                 COALESCE(SUM(CASE WHEN d.due_date < ? THEN d.due_amount ELSE 0 END), 0) AS overdue_amount,
                 COUNT(*) AS invoice_count,
                 COALESCE(SUM(CASE WHEN d.due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_count',
                [
                    $asOfStr,
                    $d30, $d1,
                    $d60, $d31,
                    $d90, $d61,
                    $d90,
                    $asOfStr,
                    $asOfStr,
                ]
            )
            ->first();

        return $row ?? $this->emptyBucketRow();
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
     * @param  'customer'|'supplier'  $type
     * @return array<int, array<string, mixed>>
     */
    private function topOverduePartners(string $type, ?int $branchId, Carbon $asOf, bool $isBase = false, ?int $companyId = null): array
    {
        $asOfStr = $asOf->toDateString();

        if ($type === 'customer') {
            $partnerTable = 'customers';
            $partnerAlias = 'c';
            $partnerFk = 'customer_id';
            $partnerNameCol = 'customer_name';
            $countCol = 'invoice_count';
        } else {
            $partnerTable = 'suppliers';
            $partnerAlias = 's';
            $partnerFk = 'supplier_id';
            $partnerNameCol = 'supplier_name';
            $countCol = 'bill_count';
        }

        $documents = $this->perDocumentDueQuery($type, $asOfStr, $isBase);
        $this->applyDocumentScope($documents, $type, $branchId, $companyId);

        $overdueCase = 'CASE WHEN d.due_date < ? THEN d.due_amount ELSE 0 END';

        $rows = DB::query()
            ->fromSub($documents, 'd')
            ->join("{$partnerTable} as {$partnerAlias}", "{$partnerAlias}.id", '=', 'd.partner_id')
            ->where('d.due_amount', '>', 0)
            ->groupBy('d.partner_id', "{$partnerAlias}.name")
            ->selectRaw(
                "d.partner_id AS {$partnerFk},
                 {$partnerAlias}.name AS {$partnerNameCol},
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
