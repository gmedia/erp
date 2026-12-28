<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\AgingReportBoundaries;
use App\Actions\Reports\Concerns\BuildsCustomerInvoiceReportQuery;
use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Actions\Reports\Concerns\SumsReportTotals;
use App\Models\CustomerInvoice;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class IndexArAgingReportAction
{
    use AgingReportBoundaries;
    use BuildsCustomerInvoiceReportQuery;
    use HandlesReportQuery;
    use SumsReportTotals;

    private const SUMMARY_TOTAL_COLUMNS = [
        'grand_total',
        'amount_received',
        'credit_note_amount',
        'down_payment_applied',
        'amount_due',
        'aging_current',
        'aging_1_30',
        'aging_31_60',
        'aging_61_90',
        'aging_over_90',
    ];

    /** @var array{key: string, summary: array{as_of_date: string, totals: array<string, string>}}|null */
    private ?array $pendingArSummary = null;

    private ?int $pendingArTotal = null;

    public function execute(FormRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $combine = $this->shouldCombineSummaryCount($request);

        // Mode base menskalakan seluruh kolom (termasuk grand_total) ke IDR; guard boleh dilewati.
        $this->guardCustomerInvoiceCurrency($request, $companyId, 'AR Aging Report', allowBaseMode: true);

        $asOfDate = $this->resolveAsOfDate($request);
        $currencyMode = $this->resolveCurrencyMode($request->input('currency_mode'));

        if ($combine) {
            $combined = $this->computeCombinedSummary($request, $companyId, $asOfDate, $currencyMode);
            $this->pendingArSummary = [
                'key' => $this->summaryMemoKey($request, $companyId, $asOfDate, $currencyMode),
                'summary' => $combined['summary'],
            ];
            $this->pendingArTotal = $combined['total'];
        }

        try {
            $query = $this->buildFilteredListQuery($request, $companyId, $asOfDate, $currencyMode);

            return $this->exportOrPaginate($request, $query);
        } finally {
            $this->pendingArTotal = null;
        }
    }

    /**
     * Total + as-of untuk seluruh hasil filter (bukan satu halaman).
     *
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    public function summarize(FormRequest $request, ?int $companyId = null): array
    {
        $asOfDate = $this->resolveAsOfDate($request);
        $currencyMode = $this->resolveCurrencyMode($request->input('currency_mode'));

        if (! $this->shouldCombineSummaryCount($request)) {
            $query = $this->buildQuery($companyId, $asOfDate, $currencyMode);
            $this->applyBaseCustomerInvoiceFilters($request, $query);

            return $this->buildReportSummary($query, self::SUMMARY_TOTAL_COLUMNS, $asOfDate);
        }

        $key = $this->summaryMemoKey($request, $companyId, $asOfDate, $currencyMode);

        if ($this->pendingArSummary !== null && $this->pendingArSummary['key'] === $key) {
            $summary = $this->pendingArSummary['summary'];
            $this->pendingArSummary = null;

            return $summary;
        }

        return $this->computeCombinedSummary($request, $companyId, $asOfDate, $currencyMode)['summary'];
    }

    protected function paginateQuery(
        Request $request,
        Builder $query,
        ?int $page = null,
        bool $withQueryString = true,
        int $defaultPerPage = 15,
    ): LengthAwarePaginator {
        $perPage = (int) $request->get('per_page', $defaultPerPage);
        $result = $this->pendingArTotal !== null
            ? $query->paginate($perPage, ['*'], 'page', $page, $this->pendingArTotal)
            : ($page === null ? $query->paginate($perPage) : $query->paginate($perPage, ['*'], 'page', $page));

        return $withQueryString ? $result->withQueryString() : $result;
    }

    /**
     * Tanggal basis aging: hari ini bila tidak diisi. Semua dokumen dan
     * pelunasan setelah tanggal ini tidak ikut dihitung.
     */
    protected function resolveAsOfDate(FormRequest $request): string
    {
        return $request->filled('as_of_date')
            ? Carbon::parse($request->string('as_of_date')->toString())->toDateString()
            : Carbon::today()->toDateString();
    }

    protected function buildQuery(?int $companyId, ?string $asOfDate = null, string $currencyMode = 'original'): Builder
    {
        $asOfDate ??= Carbon::today()->toDateString();
        $boundaries = $this->agingBoundaries($asOfDate);
        $isBase = $this->isBaseCurrencyMode($currencyMode);
        $inputs = $this->buildHistoricalInputsQuery($asOfDate, $isBase);

        // Layer 2: bucket CASE dan filter > 0 merujuk kolom due yang sudah dihitung di layer 1
        // (bukan mengulang ekspresi due maupun subquery per bucket). summarize() membungkus
        // query ini sebagai derived table dan hanya menjumlahkan kolom hasil yang sederhana.
        $selectSql = implode(', ', [
            'ci.id as customer_invoice_id',
            'ci.invoice_number',
            'ci.invoice_date',
            'ci.due_date',
            'ci.report_grand_total as grand_total',
            'ci.report_amount_received as amount_received',
            'ci.report_credit_note_amount as credit_note_amount',
            'ci.report_down_payment_applied as down_payment_applied',
            'ci.report_amount_due as amount_due',
            'ci.status',
            'c.id as customer_id',
            'c.name as customer_name',
            'b.id as branch_id',
            'b.name as branch_name',
            $this->agingBucketSelectSql('ci', 'ci.report_amount_due'),
        ]);

        $query = CustomerInvoice::query()
            ->fromSub($inputs, 'ci')
            ->join('customers as c', 'ci.customer_id', '=', 'c.id')
            ->leftJoin('branches as b', 'ci.branch_id', '=', 'b.id')
            ->selectRaw($selectSql, $this->agingBucketBindings($boundaries));

        $query = $this->applyOpenInvoiceScopeFilters($query, $asOfDate, $companyId);

        return $query->withCasts(array_merge($this->getBaseCasts(), [
            'aging_current' => 'decimal:2',
            'aging_1_30' => 'decimal:2',
            'aging_31_60' => 'decimal:2',
            'aging_61_90' => 'decimal:2',
            'aging_over_90' => 'decimal:2',
        ]));
    }

    protected function defaultSortBy(): string
    {
        return 'invoice_date';
    }

    protected function sortAliases(): array
    {
        return $this->getBaseSortAliases();
    }

    protected function plainSortableColumns(): array
    {
        return $this->getBasePlainSortableColumns();
    }

    protected function aggregateSortableColumns(): array
    {
        return [
            'aging_current',
            'aging_1_30',
            'aging_31_60',
            'aging_61_90',
            'aging_over_90',
        ];
    }

    protected function fallbackSortBy(): string
    {
        return $this->defaultSortBy();
    }

    private function buildFilteredListQuery(
        FormRequest $request,
        ?int $companyId,
        string $asOfDate,
        string $currencyMode,
    ): Builder {
        $query = $this->buildQuery($companyId, $asOfDate, $currencyMode);

        $this->applyBaseCustomerInvoiceFilters($request, $query);
        $this->applyRequestSorting(
            $request,
            $query,
            $this->defaultSortBy(),
            $this->sortAliases(),
            $this->plainSortableColumns(),
            $this->aggregateSortableColumns(),
            $this->fallbackSortBy(),
        );

        return $query;
    }

    private function shouldCombineSummaryCount(FormRequest $request): bool
    {
        // search menyaring c.name/b.name; export memakai koleksi penuh tanpa paginator.
        return ! $request->boolean('export') && ! $request->filled('search');
    }

    private function summaryMemoKey(
        FormRequest $request,
        ?int $companyId,
        string $asOfDate,
        string $currencyMode,
    ): string {
        return implode('|', [
            (string) spl_object_id($request),
            (string) ($companyId ?? 0),
            $asOfDate,
            $currencyMode,
        ]);
    }

    private function buildHistoricalInputsQuery(string $asOfDate, bool $isBase): QueryBuilder
    {
        $rate = 'ci.exchange_rate';

        // Layer 1 (derived inputs): tiap komponen sudah diagregasi per faktur lalu di-LEFT JOIN
        // sekali per baris; derived table ini menghitung satu nilai due per faktur.
        $inputs = DB::table('customer_invoices as ci');
        $this->joinHistoricalArComponents($inputs, 'ci', $asOfDate, 'ar_in_');

        $receivedSql = $this->joinedArReceivedOriginalSql('ar_in_');
        $cnSql = 'COALESCE(ar_in_cn.credit_note_total, 0)';
        $dpSql = 'COALESCE(ar_in_dp.dp_total, 0)';
        $dueSql = $this->joinedArDueSql('ci', 'ar_in_', $isBase);
        $grandSql = $isBase
            ? $this->grandTotalBaseSql('ci', 'grand_total', 'base_grand_total', $rate)
            : 'ci.grand_total';

        $receivedReportSql = $isBase ? $this->scaleToBaseSql($receivedSql, $rate) : $receivedSql;
        $cnReportSql = $isBase ? $this->scaleToBaseSql($cnSql, $rate) : $cnSql;
        $dpReportSql = $isBase ? $this->scaleToBaseSql($dpSql, $rate) : $dpSql;

        return $inputs
            ->select([
                'ci.id',
                'ci.customer_id',
                'ci.branch_id',
                'ci.company_id',
                'ci.invoice_number',
                'ci.invoice_date',
                'ci.due_date',
                'ci.status',
            ])
            ->selectRaw($grandSql . ' as report_grand_total')
            ->selectRaw($receivedReportSql . ' as report_amount_received')
            ->selectRaw($cnReportSql . ' as report_credit_note_amount')
            ->selectRaw($dpReportSql . ' as report_down_payment_applied')
            ->selectRaw($dueSql . ' as report_amount_due');
    }

    /**
     * @return array{total: int, summary: array{as_of_date: string, totals: array<string, string>}}
     */
    private function computeCombinedSummary(
        FormRequest $request,
        ?int $companyId,
        string $asOfDate,
        string $currencyMode,
    ): array {
        $isBase = $this->isBaseCurrencyMode($currencyMode);
        $inputs = $this->buildHistoricalInputsQuery($asOfDate, $isBase);
        $d = 'ci.report_amount_due';

        $sumBuckets = implode(', ', [
            $this->sumBucketAggregateSql('ci.due_date >= ?', 'aging_current', $d),
            $this->sumBucketAggregateSql('ci.due_date BETWEEN ? AND ?', 'aging_1_30', $d),
            $this->sumBucketAggregateSql('ci.due_date BETWEEN ? AND ?', 'aging_31_60', $d),
            $this->sumBucketAggregateSql('ci.due_date BETWEEN ? AND ?', 'aging_61_90', $d),
            $this->sumBucketAggregateSql('ci.due_date < ?', 'aging_over_90', $d),
        ]);

        $selectSql = implode(', ', [
            'COUNT(*) as aggregate_count',
            'COALESCE(SUM(ci.report_grand_total), 0) as grand_total',
            'COALESCE(SUM(ci.report_amount_received), 0) as amount_received',
            'COALESCE(SUM(ci.report_credit_note_amount), 0) as credit_note_amount',
            'COALESCE(SUM(ci.report_down_payment_applied), 0) as down_payment_applied',
            'COALESCE(SUM(ci.report_amount_due), 0) as amount_due',
            $sumBuckets,
        ]);

        $query = CustomerInvoice::query()
            ->fromSub($inputs, 'ci')
            ->selectRaw($selectSql, $this->agingBucketBindings($this->agingBoundaries($asOfDate)));

        $query = $this->applyOpenInvoiceScopeFilters($query, $asOfDate, $companyId);
        $this->applyBaseCustomerInvoiceFilters($request, $query);

        $row = $query->first();
        $totals = [];
        foreach (self::SUMMARY_TOTAL_COLUMNS as $column) {
            $totals[$column] = number_format((float) ($row->{$column} ?? 0), 2, '.', '');
        }

        return [
            'total' => (int) ($row->aggregate_count ?? 0),
            'summary' => [
                'as_of_date' => $asOfDate,
                'totals' => $totals,
            ],
        ];
    }

    private function sumBucketAggregateSql(string $condition, string $alias, string $dueColumn): string
    {
        $case = "CASE WHEN {$condition} THEN {$dueColumn} ELSE 0 END";

        return "COALESCE(SUM({$case}), 0) as {$alias}";
    }

    private function applyOpenInvoiceScopeFilters(Builder $query, string $asOfDate, ?int $companyId): Builder
    {
        // Draft/cancelled/void tidak ikut. Paid tetap tampil bila sisa historis
        // pada as_of > 0 (lunas setelah as_of); sisa 0 disaring di sini.
        return $query
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->whereDate('ci.invoice_date', '<=', $asOfDate)
            ->where('ci.report_amount_due', '>', 0)
            ->tap(fn (Builder $q) => CompanyQueryScope::applyColumn($q, 'ci.company_id', $companyId));
    }
}
