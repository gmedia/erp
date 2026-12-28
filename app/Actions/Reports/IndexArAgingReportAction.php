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
        if (! $this->shouldCombineSummaryCount($request)) {
            return $this->executeDefault($request, $companyId);
        }

        $this->guardCustomerInvoiceCurrency($request, $companyId, 'AR Aging Report', allowBaseMode: true);

        $asOfDate = $this->resolveAsOfDate($request);
        $currencyMode = $this->resolveCurrencyMode($request->input('currency_mode'));
        $combined = $this->computeCombinedSummary($request, $companyId, $asOfDate, $currencyMode);

        $this->pendingArSummary = [
            'key' => $this->summaryMemoKey($request, $companyId, $asOfDate, $currencyMode),
            'summary' => $combined['summary'],
        ];
        $this->pendingArTotal = $combined['total'];

        try {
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
        if (! $this->shouldCombineSummaryCount($request)) {
            return $this->summarizeDefault($request, $companyId);
        }

        $asOfDate = $this->resolveAsOfDate($request);
        $currencyMode = $this->resolveCurrencyMode($request->input('currency_mode'));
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

        if ($this->pendingArTotal === null) {
            $result = $page === null
                ? $query->paginate($perPage)
                : $query->paginate($perPage, ['*'], 'page', $page);
        } else {
            $result = $query->paginate($perPage, ['*'], 'page', $page, $this->pendingArTotal);
        }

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

        $inputs->select([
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
            ->selectRaw(($isBase ? $this->scaleToBaseSql($receivedSql, $rate) : $receivedSql) . ' as report_amount_received')
            ->selectRaw(($isBase ? $this->scaleToBaseSql($cnSql, $rate) : $cnSql) . ' as report_credit_note_amount')
            ->selectRaw(($isBase ? $this->scaleToBaseSql($dpSql, $rate) : $dpSql) . ' as report_down_payment_applied')
            ->selectRaw($dueSql . ' as report_amount_due');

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

        return CustomerInvoice::query()
            ->fromSub($inputs, 'ci')
            ->join('customers as c', 'ci.customer_id', '=', 'c.id')
            ->leftJoin('branches as b', 'ci.branch_id', '=', 'b.id')
            ->selectRaw($selectSql, $this->agingBucketBindings($boundaries))
            // Draft/cancelled/void tidak ikut. Paid tetap tampil bila sisa historis
            // pada as_of > 0 (lunas setelah as_of); sisa 0 disaring di bawah.
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->whereDate('ci.invoice_date', '<=', $asOfDate)
            ->where('ci.report_amount_due', '>', 0)
            ->tap(fn (Builder $query) => CompanyQueryScope::applyColumn($query, 'ci.company_id', $companyId))
            ->withCasts(array_merge($this->getBaseCasts(), [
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

    private function executeDefault(FormRequest $request, ?int $companyId): LengthAwarePaginator|Collection
    {
        // Mode base menskalakan seluruh kolom (termasuk grand_total) ke IDR; guard boleh dilewati.
        $this->guardCustomerInvoiceCurrency($request, $companyId, 'AR Aging Report', allowBaseMode: true);

        $query = $this->buildQuery(
            $companyId,
            $this->resolveAsOfDate($request),
            $this->resolveCurrencyMode($request->input('currency_mode')),
        );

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

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    private function summarizeDefault(FormRequest $request, ?int $companyId): array
    {
        $asOfDate = $this->resolveAsOfDate($request);
        $query = $this->buildQuery(
            $companyId,
            $asOfDate,
            $this->resolveCurrencyMode($request->input('currency_mode')),
        );

        $this->applyBaseCustomerInvoiceFilters($request, $query);

        return $this->buildReportSummary($query, self::SUMMARY_TOTAL_COLUMNS, $asOfDate);
    }

    /**
     * Jalur gabungan hanya dipakai bila ringkasan tidak perlu filter teks pada relasi
     * (search) dan bukan export koleksi penuh; keduanya memakai jalur default persis.
     */
    private function shouldCombineSummaryCount(FormRequest $request): bool
    {
        return ! $request->boolean('export') && ! $request->filled('search');
    }

    private function summaryMemoKey(FormRequest $request, ?int $companyId, string $asOfDate, string $currencyMode): string
    {
        return spl_object_id($request) . '|' . ($companyId ?? 0) . '|' . $asOfDate . '|' . $currencyMode;
    }

    /**
     * Menghitung total baris (COUNT) dan seluruh total ringkasan dalam satu query agregat
     * di atas input historis yang sama, sehingga paginator tidak perlu query COUNT kedua.
     *
     * @return array{total: int, summary: array{as_of_date: string, totals: array<string, string>}}
     */
    private function computeCombinedSummary(
        FormRequest $request,
        ?int $companyId,
        string $asOfDate,
        string $currencyMode,
    ): array {
        $boundaries = $this->agingBoundaries($asOfDate);
        $isBase = $this->isBaseCurrencyMode($currencyMode);
        $rate = 'ci.exchange_rate';

        $inputs = DB::table('customer_invoices as ci');
        $this->joinHistoricalArComponents($inputs, 'ci', $asOfDate, 'ar_in_');

        $receivedSql = $this->joinedArReceivedOriginalSql('ar_in_');
        $cnSql = 'COALESCE(ar_in_cn.credit_note_total, 0)';
        $dpSql = 'COALESCE(ar_in_dp.dp_total, 0)';
        $dueSql = $this->joinedArDueSql('ci', 'ar_in_', $isBase);
        $grandSql = $isBase
            ? $this->grandTotalBaseSql('ci', 'grand_total', 'base_grand_total', $rate)
            : 'ci.grand_total';

        $inputs->select([
            'ci.id',
            'ci.customer_id',
            'ci.branch_id',
            'ci.company_id',
            'ci.due_date',
            'ci.status',
            'ci.invoice_date',
        ])
            ->selectRaw($grandSql . ' as report_grand_total')
            ->selectRaw(($isBase ? $this->scaleToBaseSql($receivedSql, $rate) : $receivedSql) . ' as report_amount_received')
            ->selectRaw(($isBase ? $this->scaleToBaseSql($cnSql, $rate) : $cnSql) . ' as report_credit_note_amount')
            ->selectRaw(($isBase ? $this->scaleToBaseSql($dpSql, $rate) : $dpSql) . ' as report_down_payment_applied')
            ->selectRaw($dueSql . ' as report_amount_due');

        $d = 'ci.report_amount_due';
        $sumBuckets = implode(', ', [
            "COALESCE(SUM(CASE WHEN ci.due_date >= ? THEN {$d} ELSE 0 END), 0) as aging_current",
            "COALESCE(SUM(CASE WHEN ci.due_date BETWEEN ? AND ? THEN {$d} ELSE 0 END), 0) as aging_1_30",
            "COALESCE(SUM(CASE WHEN ci.due_date BETWEEN ? AND ? THEN {$d} ELSE 0 END), 0) as aging_31_60",
            "COALESCE(SUM(CASE WHEN ci.due_date BETWEEN ? AND ? THEN {$d} ELSE 0 END), 0) as aging_61_90",
            "COALESCE(SUM(CASE WHEN ci.due_date < ? THEN {$d} ELSE 0 END), 0) as aging_over_90",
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
            ->selectRaw($selectSql, $this->agingBucketBindings($boundaries))
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->whereDate('ci.invoice_date', '<=', $asOfDate)
            ->where('ci.report_amount_due', '>', 0)
            ->tap(fn (Builder $q) => CompanyQueryScope::applyColumn($q, 'ci.company_id', $companyId));

        $this->applyBaseCustomerInvoiceFilters($request, $query);

        $row = $query->first();
        $totals = [];
        foreach (self::SUMMARY_TOTAL_COLUMNS as $column) {
            $totals[$column] = number_format((float) ($row->{$column} ?? 0), 2, '.', '');
        }

        return [
            'total' => (int) ($row->aggregate_count ?? 0),
            'summary' => [
                'as_of_date' => $asOfDate !== '' ? Carbon::parse($asOfDate)->toDateString() : Carbon::today()->toDateString(),
                'totals' => $totals,
            ],
        ];
    }
}
