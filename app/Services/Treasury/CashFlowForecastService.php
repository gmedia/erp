<?php

namespace App\Services\Treasury;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Models\CashFlowForecastAdjustment;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\PurchaseOrder;
use App\Models\RecurringJournal;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SupplierBill;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Mesin proyeksi arus kas (T3B-PR3, #1047). Stateless & aman untuk Octane.
 *
 * Seluruh aritmetika uang memakai BCMath (skala 2). DILARANG cast `(float)`.
 *
 * Prinsip tanpa penghitungan ganda:
 * - SalesOrder terbuka hanya menyumbang sisa `grand_total - billed_amount` (tagihan sudah dicatat di CustomerInvoice).
 * - PurchaseOrder terbuka hanya menyumbang sisa `grand_total - billed` (tagihan sudah dicatat di SupplierBill).
 * - Jurnal berulang hanya baris yang menyentuh akun `is_cash_flow = true`.
 */
class CashFlowForecastService
{
    public const SCALE = 2;

    public const RATE_SCALE = 6;

    public const SCENARIO_BASE = 'base';

    public const SCENARIO_OPTIMISTIC = 'optimistic';

    public const SCENARIO_PESSIMISTIC = 'pessimistic';

    public const SCENARIOS = [self::SCENARIO_BASE, self::SCENARIO_OPTIMISTIC, self::SCENARIO_PESSIMISTIC];

    public const HORIZONS = [30, 60, 90, 180];

    public const GRANULARITIES = ['weekly', 'monthly'];

    public const DEFAULT_HORIZON = 90;

    /**
     * Koefisien skenario (didokumentasikan di respons `scenario_assumptions`).
     * - base: AR & AP tanpa penyesuaian.
     * - optimistic: penerimaan AR x1.05, pembayaran AP x0.95 (pelunasan lebih cepat & lebih hemat).
     * - pessimistic: penerimaan AR x0.90 dan ditunda 14 hari; pembayaran AP x1.05.
     */
    public const SCENARIO_FACTORS = [
        self::SCENARIO_BASE => ['inflow' => '1.00', 'outflow' => '1.00', 'inflow_delay_days' => 0],
        self::SCENARIO_OPTIMISTIC => ['inflow' => '1.05', 'outflow' => '0.95', 'inflow_delay_days' => 0],
        self::SCENARIO_PESSIMISTIC => ['inflow' => '0.90', 'outflow' => '1.05', 'inflow_delay_days' => 14],
    ];

    public const SOURCE_CUSTOMER_INVOICE = 'customer_invoice';

    public const SOURCE_SALES_ORDER = 'sales_order_unbilled';

    public const SOURCE_SALES_MILESTONE = 'sales_order_milestone';

    public const SOURCE_RECURRING_JOURNAL = 'recurring_journal';

    public const SOURCE_ADJUSTMENT = 'adjustment';

    public const SOURCE_SUPPLIER_BILL = 'supplier_bill';

    public const SOURCE_PURCHASE_ORDER = 'purchase_order_unbilled';

    public const SOURCE_PAYABLE_HOOK = 'payable_hook';

    /**
     * Sumber pipeline operasional AR/AP yang dikenai koefisien & penundaan skenario.
     * Penyesuaian manual (sudah spesifik per skenario) dan jurnal berulang tetap TIDAK terdistorsi.
     */
    public const SCENARIO_SENSITIVE_SOURCES = [
        self::SOURCE_CUSTOMER_INVOICE,
        self::SOURCE_SALES_ORDER,
        self::SOURCE_SALES_MILESTONE,
        self::SOURCE_SUPPLIER_BILL,
        self::SOURCE_PURCHASE_ORDER,
    ];

    private const MAX_OCCURRENCE_STEPS = 5000;

    private const OPENING_REFERENCE_PATTERN = 'OPENING-FY-%';

    /** Status yang tidak lagi menyisakan kewajiban/piutang. */
    private const CLOSED_INVOICE_STATUSES = ['paid', 'cancelled', 'void', 'draft'];

    private const CLOSED_BILL_STATUSES = ['paid', 'cancelled', 'void', 'draft'];

    public function __construct(
        private readonly ResolveExchangeRateAction $exchangeRates,
    ) {}

    /**
     * Saldo kas (akun `is_cash_flow`) per tanggal, BCMath. Mengecualikan jurnal saldo awal lintas tahun
     * buku (`OPENING-FY-%`) agar tidak dihitung ganda dengan mutasi tahun berjalan.
     */
    public function getCashBalanceAsOf(string $asOfDate, ?int $branchId = null, ?int $companyId = null): string
    {
        $query = DB::table('journal_entry_lines as jel')
            ->join('journal_entries as je', 'je.id', '=', 'jel.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jel.account_id')
            ->where('je.status', 'posted')
            ->where('a.is_cash_flow', true)
            ->whereDate('je.entry_date', '<=', $asOfDate)
            ->where(fn ($q) => $q->whereNull('je.reference')
                ->orWhere('je.reference', 'not like', self::OPENING_REFERENCE_PATTERN))
            ->when($branchId !== null, fn ($q) => $q->where('jel.branch_id', $branchId));

        // Batas perusahaan (#1181): saldo kas hanya dari jurnal perusahaan aktif.
        CompanyQueryScope::applyColumn($query, 'je.company_id', $companyId);

        $total = '0.00';

        foreach ($query->select(['jel.debit', 'jel.credit'])->get() as $line) {
            $total = bcadd($total, bcsub((string) $line->debit, (string) $line->credit, self::SCALE), self::SCALE);
        }

        return $total;
    }

    /**
     * @param  array{as_of_date?: string|null, horizon_days?: int|string|null, granularity?: string|null, scenario?: string|null, branch_id?: int|null, company_id?: int|null, min_cash_threshold?: string|null}  $params
     * @return array<string, mixed>
     */
    public function forecast(array $params): array
    {
        $asOf = Carbon::parse($params['as_of_date'] ?? Carbon::today()->toDateString())->startOfDay();
        $horizon = (int) ($params['horizon_days'] ?? self::DEFAULT_HORIZON);
        $granularity = (string) ($params['granularity'] ?? 'weekly');
        $scenario = (string) ($params['scenario'] ?? self::SCENARIO_BASE);
        $branchId = isset($params['branch_id']) ? (int) $params['branch_id'] : null;
        // Batas perusahaan (#1178): null = tanpa batas (caller lama/command); controller & tool asisten mengisinya.
        $companyId = isset($params['company_id']) ? (int) $params['company_id'] : null;
        $threshold = $this->normalizeMoney($params['min_cash_threshold'] ?? '0.00');

        if (! in_array($horizon, self::HORIZONS, true)) {
            throw new InvalidArgumentException('horizon_days must be one of 30, 60, 90, 180.');
        }

        if (! in_array($granularity, self::GRANULARITIES, true)) {
            throw new InvalidArgumentException('granularity must be weekly or monthly.');
        }

        if (! array_key_exists($scenario, self::SCENARIO_FACTORS)) {
            throw new InvalidArgumentException('scenario must be base, optimistic, or pessimistic.');
        }

        $end = $asOf->copy()->addDays($horizon);
        $factors = self::SCENARIO_FACTORS[$scenario];
        $openingBalance = $this->getCashBalanceAsOf($asOf->toDateString(), $branchId, $companyId);
        $buckets = $this->buildBuckets($asOf, $end, $granularity);

        $items = [
            ...$this->customerInvoiceItems($asOf, $end, $branchId, $companyId),
            ...$this->salesOrderUnbilledItems($asOf, $end, $branchId, $companyId),
            ...$this->salesMilestoneItems($asOf, $end, $branchId, $companyId),
            ...$this->recurringItems($asOf, $end, $branchId, 'inflow', $companyId),
            ...$this->adjustmentItems($asOf, $end, $branchId, $scenario, 'inflow', $companyId),
            ...$this->supplierBillItems($asOf, $end, $branchId, $companyId),
            ...$this->purchaseOrderUnbilledItems($asOf, $end, $branchId, $companyId),
            ...$this->recurringItems($asOf, $end, $branchId, 'outflow', $companyId),
            ...$this->adjustmentItems($asOf, $end, $branchId, $scenario, 'outflow', $companyId),
            ...$this->payableHookItems($asOf, $end, $branchId, $companyId),
            ...$this->payrollRunItems($asOf, $end, $branchId, $companyId),
        ];

        $unscheduled = [];
        $drilldown = [];

        foreach ($items as $item) {
            $sensitive = in_array($item['source'], self::SCENARIO_SENSITIVE_SOURCES, true);
            $factor = $sensitive
                ? ($item['direction'] === 'inflow' ? $factors['inflow'] : $factors['outflow'])
                : '1.00';
            $amount = bcmul($item['amount_idr'], $factor, self::SCALE);

            if ($item['date'] === null) {
                $unscheduled[] = $this->drilldownRow($item, $amount, null);
                $drilldown[] = $this->drilldownRow($item, $amount, null);

                continue;
            }

            $adjustedDate = $sensitive && $item['direction'] === 'inflow' && $factors['inflow_delay_days'] > 0
                ? $item['date']->copy()->addDays($factors['inflow_delay_days'])
                : $item['date'];

            $drilldown[] = $this->drilldownRow($item, $amount, $adjustedDate);

            $bucketIndex = $this->bucketIndexFor($buckets, $adjustedDate);

            if ($bucketIndex === null) {
                continue;
            }

            $source = $item['source'];
            $buckets[$bucketIndex]['_source_totals'][$source] = bcadd(
                $buckets[$bucketIndex]['_source_totals'][$source] ?? '0.00',
                $amount,
                self::SCALE,
            );

            $column = $item['direction'] === 'inflow' ? 'inflows' : 'outflows';
            $buckets[$bucketIndex][$column] = bcadd($buckets[$bucketIndex][$column], $amount, self::SCALE);
        }

        $running = $openingBalance;
        $alerts = [];

        foreach ($buckets as $index => $bucket) {
            $net = bcsub($bucket['inflows'], $bucket['outflows'], self::SCALE);
            $closing = bcadd($running, $net, self::SCALE);
            $isShortfall = bccomp($closing, $threshold, self::SCALE) < 0;

            $buckets[$index] = [
                'period_start' => $bucket['period_start'],
                'period_end' => $bucket['period_end'],
                'label' => $bucket['label'],
                'inflows' => $bucket['inflows'],
                'outflows' => $bucket['outflows'],
                'net_cash_flow' => $net,
                'opening_balance' => $running,
                'closing_balance' => $closing,
                'by_source' => $this->formatBySource($bucket['_source_totals']),
                'is_shortfall' => $isShortfall,
            ];

            if ($isShortfall) {
                $alerts[] = [
                    'period_start' => $bucket['period_start'],
                    'period_end' => $bucket['period_end'],
                    'label' => $bucket['label'],
                    'closing_balance' => $closing,
                    'min_cash_threshold' => $threshold,
                    'shortfall_amount' => bcsub($threshold, $closing, self::SCALE),
                ];
            }

            $running = $closing;
        }

        return [
            'as_of_date' => $asOf->toDateString(),
            'horizon_days' => $horizon,
            'granularity' => $granularity,
            'scenario' => $scenario,
            'branch_id' => $branchId,
            'currency' => 'IDR',
            'min_cash_threshold' => $threshold,
            'opening_cash_balance' => $openingBalance,
            'scenario_assumptions' => $this->scenarioAssumptions(),
            'buckets' => $buckets,
            'shortfall_alerts' => $alerts,
            'unscheduled_items' => $unscheduled,
            'drilldown_items' => $drilldown,
        ];
    }

    /**
     * @return array<string, array{inflow_factor: string, outflow_factor: string, inflow_delay_days: int, description: string}>
     */
    public function scenarioAssumptions(): array
    {
        return [
            self::SCENARIO_BASE => [
                'inflow_factor' => '1.00',
                'outflow_factor' => '1.00',
                'inflow_delay_days' => 0,
                'description' => 'Jadwal jatuh tempo dokumen apa adanya.',
            ],
            self::SCENARIO_OPTIMISTIC => [
                'inflow_factor' => '1.05',
                'outflow_factor' => '0.95',
                'inflow_delay_days' => 0,
                'description' => 'Penagihan 5% lebih cepat terkumpul; pembayaran pemasok 5% lebih hemat.',
            ],
            self::SCENARIO_PESSIMISTIC => [
                'inflow_factor' => '0.90',
                'outflow_factor' => '1.05',
                'inflow_delay_days' => 14,
                'description' => 'Penerimaan piutang 10% lebih rendah dan tertunda 14 hari; pembayaran 5% lebih tinggi.',
            ],
        ];
    }

    /**
     * Konversi nominal ke IDR (BCMath). Kurs komersial PSAK 10 <= tanggal; fallback ke `exchange_rate` dokumen.
     *
     * @return array{amount_idr: string, rate: string, rate_source: string}
     */
    public function convertToIdr(string $amount, string $currency, ?string $documentRate, Carbon $asOf, ?int $branchId, ?int $companyId = null): array
    {
        $code = strtoupper($currency);

        if ($code === 'IDR' || $code === '') {
            return ['amount_idr' => $this->normalizeMoney($amount), 'rate' => '1.000000', 'rate_source' => 'base'];
        }

        // resolveRecord() tidak melempar saat kurs belum ada; proyeksi memakai fallback dokumen.
        $marketRecord = $this->exchangeRates->resolveRecord(
            $code,
            'IDR',
            ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            $asOf,
            $branchId,
            $companyId,
        );

        $rate = null;
        $source = 'unavailable';

        if ($marketRecord !== null) {
            $marketRate = bcadd((string) $marketRecord->rate, '0', self::RATE_SCALE);

            if (bccomp($marketRate, '0', self::RATE_SCALE) > 0) {
                $rate = $marketRate;
                $source = 'market_psak10';
            }
        }

        if ($rate === null && $documentRate !== null && is_numeric($documentRate)) {
            $docRate = bcadd($documentRate, '0', self::RATE_SCALE);

            if (bccomp($docRate, '0', self::RATE_SCALE) > 0) {
                $rate = $docRate;
                $source = 'document';
            }
        }

        $rate ??= '1.000000';

        return [
            'amount_idr' => bcmul($amount, $rate, self::SCALE),
            'rate' => $rate,
            'rate_source' => $source,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function customerInvoiceItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        return $this->openDocumentItems(
            CustomerInvoice::query()->whereNotIn('status', self::CLOSED_INVOICE_STATUSES),
            'inflow',
            self::SOURCE_CUSTOMER_INVOICE,
            'invoice_number',
            'invoice:',
            'Piutang jatuh tempo',
            $asOf,
            $end,
            $branchId,
            $companyId,
        );
    }

    /**
     * Pembangun bersama piutang/utang terbuka. Dokumen lewat jatuh tempo (`due_date < asOf`) dimasukkan
     * ke tanggal `asOf` (bucket pertama) agar tidak hilang diam-diam dari proyeksi.
     *
     * @template TDocument of CustomerInvoice|SupplierBill
     *
     * @param  Builder<TDocument>  $query
     * @return list<array<string, mixed>>
     */
    private function openDocumentItems(
        Builder $query,
        string $direction,
        string $source,
        string $numberColumn,
        string $referencePrefix,
        string $label,
        Carbon $asOf,
        Carbon $end,
        ?int $branchId,
        ?int $companyId = null,
    ): array {
        $items = [];

        CompanyQueryScope::apply($query, $companyId);

        $query
            ->where('amount_due', '>', 0)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', $numberColumn, 'branch_id', 'due_date', 'currency', 'amount_due', 'exchange_rate'])
            ->each(function (Model $document) use (&$items, $direction, $source, $numberColumn, $referencePrefix, $label, $asOf, $end, $companyId): void {
                $dueDate = Carbon::parse($document->due_date)->startOfDay();

                if ($dueDate->gt($end)) {
                    return;
                }

                $items[] = $this->makeItem(
                    $direction,
                    $source,
                    $dueDate->lt($asOf) ? $asOf->copy() : $dueDate,
                    (string) $document->amount_due,
                    (string) $document->currency,
                    $this->rateString($document->exchange_rate),
                    $asOf,
                    $document->branch_id,
                    $referencePrefix . ($document->{$numberColumn} ?? $document->id),
                    $label,
                    $companyId,
                );
            });

        return $items;
    }

    /**
     * Sisa tagihan SO yang belum ditagihkan. Milestone SO dihitung terpisah.
     *
     * @return list<array<string, mixed>>
     */
    private function salesOrderUnbilledItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        $items = [];

        SalesOrder::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->whereIn('status', SalesOrder::OPEN_EXPOSURE_STATUSES)
            ->where('billing_mode', SalesOrder::BILLING_MODE_STANDARD)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get(['id', 'order_number', 'branch_id', 'expected_delivery_date', 'currency', 'grand_total', 'billed_amount', 'exchange_rate'])
            ->each(function (SalesOrder $order) use (&$items, $asOf, $end, $companyId): void {
                $remaining = bcsub((string) $order->grand_total, (string) $order->billed_amount, self::SCALE);

                if (bccomp($remaining, '0', self::SCALE) <= 0) {
                    return;
                }

                $dueDate = $order->expected_delivery_date !== null
                    ? Carbon::parse($order->expected_delivery_date)->startOfDay()
                    : null;

                if ($dueDate !== null && ($dueDate->lt($asOf) || $dueDate->gt($end))) {
                    return;
                }

                $items[] = $this->makeItem(
                    'inflow',
                    self::SOURCE_SALES_ORDER,
                    $dueDate,
                    $remaining,
                    (string) $order->currency,
                    $this->rateString($order->exchange_rate),
                    $asOf,
                    $order->branch_id,
                    'so:' . $order->order_number,
                    'Sisa tagihan SO belum ditagihkan',
                    $companyId,
                );
            });

        return $items;
    }

    /**
     * Milestone pending tanpa invoice. Tanpa tanggal -> `unscheduled` (transparan).
     *
     * @return list<array<string, mixed>>
     */
    private function salesMilestoneItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        $items = [];

        SalesOrderBillingMilestone::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->with('salesOrder:id,order_number,branch_id,expected_delivery_date,currency,exchange_rate')
            ->where('status', SalesOrderBillingMilestone::STATUS_PENDING)
            ->whereNull('customer_invoice_id')
            ->whereHas('salesOrder', fn ($q) => $q->whereIn('status', SalesOrder::OPEN_EXPOSURE_STATUSES)->tap(fn ($so) => CompanyQueryScope::apply($so, $companyId)))
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->each(function (SalesOrderBillingMilestone $milestone) use (&$items, $asOf, $end, $companyId): void {
                $order = $milestone->salesOrder;

                $dueDate = $order->expected_delivery_date !== null
                    ? Carbon::parse($order->expected_delivery_date)->startOfDay()
                    : null;

                if ($dueDate !== null && ($dueDate->lt($asOf) || $dueDate->gt($end))) {
                    return;
                }

                $items[] = $this->makeItem(
                    'inflow',
                    self::SOURCE_SALES_MILESTONE,
                    $dueDate,
                    (string) $milestone->amount,
                    (string) $order->currency,
                    $this->rateString($order->exchange_rate),
                    $asOf,
                    $milestone->branch_id,
                    'so:' . $order->order_number . '#' . $milestone->sequence,
                    'Termin milestone belum ditagihkan',
                    $companyId,
                );
            });

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function supplierBillItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        return $this->openDocumentItems(
            SupplierBill::query()->whereNotIn('status', self::CLOSED_BILL_STATUSES),
            'outflow',
            self::SOURCE_SUPPLIER_BILL,
            'bill_number',
            'bill:',
            'Utang pemasok jatuh tempo',
            $asOf,
            $end,
            $branchId,
            $companyId,
        );
    }

    /**
     * PO terbuka: sisa = grand_total - total tagihan SupplierBill aktif yang menautkan PO itu.
     * Cabang PO diturunkan dari gudang (`warehouse.branch_id`).
     *
     * @return list<array<string, mixed>>
     */
    private function purchaseOrderUnbilledItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        $items = [];

        $orders = PurchaseOrder::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->with('warehouse:id,branch_id')
            ->whereIn('status', ['confirmed', 'partially_received', 'fully_received'])
            ->when($branchId !== null, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('branch_id', $branchId)))
            ->get(['id', 'po_number', 'warehouse_id', 'order_date', 'expected_delivery_date', 'currency', 'grand_total', 'exchange_rate']);

        $billedByOrder = $this->billedAmountsByPurchaseOrder($orders->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $orders->each(function (PurchaseOrder $po) use (&$items, $asOf, $end, $billedByOrder, $companyId): void {
            $remaining = bcsub((string) $po->grand_total, $billedByOrder[(int) $po->id] ?? '0.00', self::SCALE);

            if (bccomp($remaining, '0', self::SCALE) <= 0) {
                return;
            }

            $dueDate = Carbon::parse($po->expected_delivery_date ?? $po->order_date)->startOfDay();

            if ($dueDate->lt($asOf) || $dueDate->gt($end)) {
                return;
            }

            $items[] = $this->makeItem(
                'outflow',
                self::SOURCE_PURCHASE_ORDER,
                $dueDate,
                $remaining,
                (string) $po->currency,
                $this->rateString($po->exchange_rate),
                $asOf,
                $po->warehouse->branch_id,
                'po:' . $po->po_number,
                'Sisa PO belum ditagihkan',
                $companyId,
            );
        });

        return $items;
    }

    /**
     * Total tagihan SupplierBill aktif per PO dalam satu query (anti N+1).
     *
     * @param  list<int>  $purchaseOrderIds
     * @return array<int, string>
     */
    private function billedAmountsByPurchaseOrder(array $purchaseOrderIds): array
    {
        if ($purchaseOrderIds === []) {
            return [];
        }

        $totals = [];

        SupplierBill::query()
            ->whereIn('purchase_order_id', $purchaseOrderIds)
            ->whereNotIn('status', ['cancelled', 'void', 'draft'])
            ->get(['purchase_order_id', 'grand_total'])
            ->each(function (SupplierBill $bill) use (&$totals): void {
                $key = (int) $bill->purchase_order_id;
                $totals[$key] = bcadd($totals[$key] ?? '0.00', (string) $bill->grand_total, self::SCALE);
            });

        return $totals;
    }

    /**
     * Jurnal berulang aktif: hanya baris ke akun kas. Debit = inflow, credit = outflow.
     *
     * @return list<array<string, mixed>>
     */
    private function recurringItems(Carbon $asOf, Carbon $end, ?int $branchId, string $direction, ?int $companyId = null): array
    {
        $items = [];

        RecurringJournal::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->where('is_active', true)
            ->with(['lines' => fn ($q) => $q->with('account:id,is_cash_flow')])
            ->get()
            ->each(function (RecurringJournal $template) use (&$items, $asOf, $end, $branchId, $direction, $companyId): void {
                $occurrences = $this->occurrencesBetween($template, $asOf, $end);

                if ($occurrences === []) {
                    return;
                }

                foreach ($template->lines as $line) {
                    if (! $line->account->is_cash_flow) {
                        continue;
                    }

                    // Template company-wide (branch null pada baris) hanya ikut proyeksi global.
                    if ($branchId !== null && ($line->branch_id === null || (int) $line->branch_id !== $branchId)) {
                        continue;
                    }

                    $amount = $direction === 'inflow' ? (string) $line->debit : (string) $line->credit;

                    if (bccomp($amount, '0', self::SCALE) <= 0) {
                        continue;
                    }

                    foreach ($occurrences as $occurrence) {
                        $items[] = $this->makeItem(
                            $direction,
                            self::SOURCE_RECURRING_JOURNAL,
                            $occurrence,
                            $amount,
                            'IDR',
                            '1',
                            $asOf,
                            $line->branch_id,
                            'rj:' . $template->id,
                            $template->name,
                            $companyId,
                        );
                    }
                }
            });

        return $items;
    }

    /**
     * @return list<Carbon>
     */
    private function occurrencesBetween(RecurringJournal $template, Carbon $asOf, Carbon $end): array
    {
        $cursor = Carbon::parse($template->next_run_date)->startOfDay();
        $limit = $template->end_date !== null ? Carbon::parse($template->end_date)->startOfDay() : null;
        $dates = [];
        $guard = 0;

        // Batas pengaman tinggi agar jadwal `daily` jangka panjang (mulai jauh sebelum asOf) tidak terpotong.
        while ($guard++ < self::MAX_OCCURRENCE_STEPS) {
            if ($cursor->gt($end) || ($limit !== null && $cursor->gt($limit))) {
                break;
            }

            if ($cursor->gte($asOf)) {
                $dates[] = $cursor->copy();
            }

            $cursor = match ($template->frequency) {
                'daily' => $cursor->addDay(),
                'weekly' => $cursor->addWeek(),
                'quarterly' => $cursor->addQuarter(),
                'annual' => $cursor->addYear(),
                default => $cursor->addMonth(),
            };
        }

        return $dates;
    }

    /**
     * Penyesuaian manual aktif untuk skenario terpilih (company-wide + cabang terpilih).
     *
     * @return list<array<string, mixed>>
     */
    private function adjustmentItems(Carbon $asOf, Carbon $end, ?int $branchId, string $scenario, string $direction, ?int $companyId = null): array
    {
        $items = [];

        CashFlowForecastAdjustment::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->where('scenario', $scenario)
            ->where('direction', $direction)
            ->where('is_active', true)
            ->whereBetween('expected_date', [$asOf->toDateString(), $end->toDateString()])
            ->when($branchId !== null, fn ($q) => $q->where(fn ($inner) => $inner
                ->whereNull('branch_id')
                ->orWhere('branch_id', $branchId)))
            ->get()
            ->each(function (CashFlowForecastAdjustment $adjustment) use (&$items, $asOf, $direction, $companyId): void {
                $items[] = $this->makeItem(
                    $direction,
                    self::SOURCE_ADJUSTMENT,
                    Carbon::parse($adjustment->expected_date)->startOfDay(),
                    (string) $adjustment->amount,
                    (string) $adjustment->currency,
                    '1',
                    $asOf,
                    $adjustment->branch_id,
                    'adj:' . $adjustment->ulid,
                    $adjustment->description,
                    $companyId,
                );
            });

        return $items;
    }

    /**
     * Kewajiban terutang lain (expense claim, uang muka, payroll) bila tabelnya ada. Dilewati bila tidak.
     * Expense claim yang sudah diselesaikan via uang muka tidak dihitung ulang.
     *
     * @return list<array<string, mixed>>
     */
    private function payableHookItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        $items = [];

        if (Schema::hasTable('expense_claims') && Schema::hasColumn('expense_claims', 'amount')) {
            $claims = DB::table('expense_claims')
                ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'expense_claims.company_id', $companyId))
                ->whereIn('status', ['approved', 'submitted'])
                ->when(Schema::hasColumn('expense_claims', 'cash_advance_id'), fn ($q) => $q->whereNull('cash_advance_id'))
                ->when($branchId !== null && Schema::hasColumn('expense_claims', 'branch_id'), fn ($q) => $q->where('branch_id', $branchId))
                ->get($this->expenseClaimColumns());

            foreach ($claims as $claim) {
                $items[] = $this->makeItem(
                    'outflow',
                    self::SOURCE_PAYABLE_HOOK,
                    $asOf->copy(),
                    (string) $claim->amount,
                    'IDR',
                    '1',
                    $asOf,
                    isset($claim->branch_id) ? (int) $claim->branch_id : $branchId,
                    'claim:' . $claim->id,
                    'Klaim biaya belum dibayar',
                    $companyId,
                );
            }
        }

        return $items;
    }

    /**
     * Hook payroll opsional: dilewati bila tabel/kolom belum tersedia.
     *
     * @return list<array<string, mixed>>
     */
    private function payrollRunItems(Carbon $asOf, Carbon $end, ?int $branchId, ?int $companyId = null): array
    {
        $items = [];

        if (! Schema::hasTable('payroll_runs')
            || ! Schema::hasColumn('payroll_runs', 'status')
            || ! Schema::hasColumn('payroll_runs', 'payment_date')
            || ! Schema::hasColumn('payroll_runs', 'net_total')) {
            return $items;
        }

        $hasBranch = Schema::hasColumn('payroll_runs', 'branch_id');

        $runs = DB::table('payroll_runs')
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'payroll_runs.company_id', $companyId))
            ->whereIn('status', ['approved', 'processing'])
            ->whereBetween('payment_date', [$asOf->toDateString(), $end->toDateString()])
            ->when($branchId !== null && $hasBranch, fn ($q) => $q->where('branch_id', $branchId))
            ->get(array_filter(['id', 'payment_date', 'net_total', $hasBranch ? 'branch_id' : null]));

        foreach ($runs as $run) {
            $items[] = $this->makeItem(
                'outflow',
                self::SOURCE_PAYABLE_HOOK,
                Carbon::parse($run->payment_date)->startOfDay(),
                (string) $run->net_total,
                'IDR',
                '1',
                $asOf,
                isset($run->branch_id) ? (int) $run->branch_id : $branchId,
                'payroll:' . $run->id,
                'Gaji karyawan terjadwal',
                $companyId,
            );
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function expenseClaimColumns(): array
    {
        return Schema::hasColumn('expense_claims', 'branch_id')
            ? ['id', 'amount', 'branch_id']
            : ['id', 'amount'];
    }

    private function rateString(mixed $rate): ?string
    {
        return $rate !== null ? (string) $rate : null;
    }

    /**
     * @return array{
     *   source: string, direction: string, date: Carbon|null, amount_idr: string, currency: string,
     *   rate: string, rate_source: string, reference: string, label: string, branch_id: int|null
     * }
     */
    private function makeItem(
        string $direction,
        string $source,
        ?Carbon $date,
        string $amount,
        string $currency,
        ?string $documentRate,
        Carbon $asOf,
        ?int $branchId,
        string $reference,
        string $label,
        ?int $companyId = null,
    ): array {
        $converted = $this->convertToIdr($amount, $currency, $documentRate, $asOf, $branchId, $companyId);

        return [
            'source' => $source,
            'direction' => $direction,
            'date' => $date,
            'amount_idr' => $converted['amount_idr'],
            'currency' => strtoupper($currency) ?: 'IDR',
            'rate' => $converted['rate'],
            'rate_source' => $converted['rate_source'],
            'reference' => $reference,
            'label' => $label,
            'branch_id' => $branchId,
        ];
    }

    /**
     * @return array{source: string, direction: string, amount_idr: string, currency: string, reference: string, label: string, branch_id: int|null, date: string|null}
     */
    private function drilldownRow(array $item, string $amount, ?Carbon $effectiveDate): array
    {
        return [
            'source' => $item['source'],
            'direction' => $item['direction'],
            'date' => $effectiveDate?->toDateString(),
            'amount_idr' => $amount,
            'currency' => $item['currency'],
            'rate' => $item['rate'],
            'rate_source' => $item['rate_source'],
            'reference' => $item['reference'],
            'label' => $item['label'],
            'branch_id' => $item['branch_id'],
        ];
    }

    /**
     * @return list<array{period_start: string, period_end: string, label: string, inflows: string, outflows: string, _source_totals: array<string, string>}>
     */
    private function buildBuckets(Carbon $asOf, Carbon $end, string $granularity): array
    {
        $buckets = [];
        $cursor = $asOf->copy();
        $index = 1;

        while ($cursor->lte($end)) {
            $periodEnd = $granularity === 'monthly'
                ? $cursor->copy()->endOfMonth()->startOfDay()
                : $cursor->copy()->addDays(6);

            if ($periodEnd->gt($end)) {
                $periodEnd = $end->copy();
            }

            $buckets[] = [
                'period_start' => $cursor->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'label' => ($granularity === 'monthly' ? 'M' : 'W') . $index,
                'inflows' => '0.00',
                'outflows' => '0.00',
                '_source_totals' => [],
            ];

            $cursor = $periodEnd->copy()->addDay();
            $index++;
        }

        return $buckets;
    }

    /**
     * @param  list<array<string, mixed>>  $buckets
     */
    private function bucketIndexFor(array $buckets, Carbon $date): ?int
    {
        foreach ($buckets as $index => $bucket) {
            if ($date->toDateString() >= $bucket['period_start'] && $date->toDateString() <= $bucket['period_end']) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $totals
     * @return array<string, string>
     */
    private function formatBySource(array $totals): array
    {
        ksort($totals);

        return $totals;
    }

    private function normalizeMoney(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.00';
        }

        return bcadd((string) $value, '0', self::SCALE);
    }
}
