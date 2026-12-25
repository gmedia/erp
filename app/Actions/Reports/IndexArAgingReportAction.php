<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\AgingReportBoundaries;
use App\Actions\Reports\Concerns\BuildsCustomerInvoiceReportQuery;
use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Actions\Reports\Concerns\SumsReportTotals;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class IndexArAgingReportAction
{
    use AgingReportBoundaries;
    use BuildsCustomerInvoiceReportQuery;
    use HandlesReportQuery;
    use SumsReportTotals;

    public function execute(FormRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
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
     * Total + as-of untuk seluruh hasil filter (bukan satu halaman).
     *
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    public function summarize(FormRequest $request, ?int $companyId = null): array
    {
        $asOfDate = $this->resolveAsOfDate($request);
        $query = $this->buildQuery(
            $companyId,
            $asOfDate,
            $this->resolveCurrencyMode($request->input('currency_mode')),
        );

        $this->applyBaseCustomerInvoiceFilters($request, $query);

        return $this->buildReportSummary($query, [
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
        ], $asOfDate);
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
        $dueSql = $isBase
            ? $this->historicalArDueBaseSql('ci', $asOfDate)
            : $this->historicalArDueSql('ci', $asOfDate);

        return $this->buildBaseCustomerInvoiceQuery(
            $companyId,
            [$this->agingBucketSelectSql('ci', $dueSql)],
            $this->agingBucketBindings($boundaries),
            $dueSql,
            $isBase
                ? $this->scaleToBaseReportSql($this->historicalReceivedSql('ci', $asOfDate))
                : $this->historicalReceivedSql('ci', $asOfDate),
            $isBase
                ? $this->scaleToBaseReportSql($this->historicalCreditNoteSql('ci', $asOfDate))
                : $this->historicalCreditNoteSql('ci', $asOfDate),
            // B6: grand_total ikut dikonversi agar konsisten dengan amount_due (keduanya IDR di mode base).
            $isBase
                ? $this->grandTotalBaseSql('ci', 'grand_total', 'base_grand_total', 'ci.exchange_rate')
                : null,
            $isBase
                ? $this->scaleToBaseReportSql($this->historicalDownPaymentSql('ci', $asOfDate))
                : $this->historicalDownPaymentSql('ci', $asOfDate),
        )
            // Draft/cancelled/void tidak ikut. Paid tetap tampil bila sisa historis
            // pada as_of > 0 (lunas setelah as_of); sisa 0 disaring di bawah.
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->whereDate('ci.invoice_date', '<=', $asOfDate)
            ->whereRaw('(' . $dueSql . ') > 0')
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
}
