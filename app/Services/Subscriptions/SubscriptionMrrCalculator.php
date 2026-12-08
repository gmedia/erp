<?php

namespace App\Services\Subscriptions;

use App\Models\Currency;
use App\Models\SubscriptionBillingRecord;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Agregat analitik langganan (T4A-PR4, #1112): MRR, ARR, jumlah per status, churn, dan total tagihan bermasalah.
 *
 * Murni agregat: TIDAK pernah memproyeksikan identitas pelanggan (dipakai bersama endpoint API dan tool Asisten AI).
 * Seluruh aritmetika uang memakai BCMath; tidak ada cast float. MRR/ARR dikelompokkan per mata uang langganan
 * (mata uang kosong = IDR) karena menjumlahkan lintas mata uang tidak bermakna.
 *
 * Definisi:
 * - MRR   = jumlah nominal berulang bulanan langganan `active` + `past_due` (harga langganan x kuantitas, dinormalkan
 *           ke bulan; interval harian/mingguan memakai 365/12 hari per bulan). Langganan `trial`/`paused`/`draft` tidak dihitung.
 * - ARR   = MRR x 12.
 * - Churn = dibatalkan dalam {@see self::CHURN_WINDOW_DAYS} hari terakhir / (basis aktif sekarang + dibatalkan pada jendela) x 100.
 * - Tagihan bermasalah: `failed` (pending + error_message, belum ada faktur), `pending` (tanpa error), dan `overdue`.
 */
class SubscriptionMrrCalculator
{
    public const CHURN_WINDOW_DAYS = 30;

    /** @var list<string> */
    public const STATUSES = ['draft', 'trial', 'active', 'paused', 'past_due', 'cancelled', 'expired'];

    /** @var list<string> */
    public const REVENUE_STATUSES = ['active', 'past_due'];

    private const SCALE = 2;

    private const WORK_SCALE = 10;

    /** Hari per bulan rata-rata (365/12) dengan presisi kerja. */
    private const DAYS_PER_MONTH = '30.4166666667';

    /** Interval penagihan -> [satuan, jumlah satuan per 1 interval]. */
    private const INTERVAL_UNITS = [
        'daily' => ['day', 1],
        'weekly' => ['day', 7],
        'monthly' => ['month', 1],
        'quarterly' => ['month', 3],
        'semi_annual' => ['month', 6],
        'annual' => ['month', 12],
    ];

    /**
     * Rekaman tagihan dianggap `failed` bila masih `pending`, belum punya faktur, dan menyimpan pesan galat.
     */
    public static function isFailed(SubscriptionBillingRecord $record): bool
    {
        return $record->status === 'pending'
            && $record->customer_invoice_id === null
            && $record->error_message !== null;
    }

    /**
     * @return array{
     *     as_of_date: string,
     *     branch_id: int|null,
     *     counts: array<string, int>,
     *     revenue_subscribers: int,
     *     recurring: list<array{currency: string, mrr: string, arr: string, subscribers: int}>,
     *     churn: array{window_days: int, cancelled_in_window: int, base: int, rate_percent: string},
     *     billing: list<array{currency: string, status: string, record_count: int, total: string}>
     * }
     */
    public function summarize(string $asOfDate, ?int $branchId = null, ?int $companyId = null): array
    {
        $asOf = (new DateTimeImmutable($asOfDate))->format('Y-m-d');

        return [
            'as_of_date' => $asOf,
            'branch_id' => $branchId,
            'counts' => $this->counts($branchId, $companyId),
            'revenue_subscribers' => $this->revenueSubscriberCount($branchId, $companyId),
            'recurring' => $this->recurring($branchId, $companyId),
            'churn' => $this->churn($asOf, $branchId, $companyId),
            'billing' => $this->billing($branchId, $companyId),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function counts(?int $branchId, ?int $companyId): array
    {
        $rows = DB::table('customer_subscriptions')
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'branch_id', $branchId, $companyId))
            ->select('status')
            ->selectRaw('COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        $counts = [];

        foreach (self::STATUSES as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
        }

        return $counts;
    }

    private function revenueSubscriberCount(?int $branchId, ?int $companyId): int
    {
        return (int) DB::table('customer_subscriptions')
            ->whereIn('status', self::REVENUE_STATUSES)
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'branch_id', $branchId, $companyId))
            ->count();
    }

    /**
     * @return list<array{currency: string, mrr: string, arr: string, subscribers: int}>
     */
    private function recurring(?int $branchId, ?int $companyId): array
    {
        $totals = [];

        $rows = DB::table('customer_subscriptions')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'customer_subscriptions.subscription_plan_id')
            ->leftJoin('currencies', 'currencies.id', '=', 'customer_subscriptions.currency_id')
            ->whereIn('customer_subscriptions.status', self::REVENUE_STATUSES)
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'customer_subscriptions.branch_id', $branchId, $companyId))
            ->select([
                'customer_subscriptions.unit_price',
                'customer_subscriptions.quantity',
                'subscription_plans.price as plan_price',
                'subscription_plans.billing_interval',
                'subscription_plans.billing_interval_count',
                'currencies.code as currency_code',
            ])
            ->orderBy('customer_subscriptions.id');

        foreach ($rows->cursor() as $row) {
            $currency = strtoupper((string) ($row->currency_code ?? Currency::BASE_IDR));
            $totals[$currency] ??= ['mrr' => '0.00', 'subscribers' => 0];
            $totals[$currency]['mrr'] = bcadd($totals[$currency]['mrr'], $this->monthlyAmount($row), self::SCALE);
            $totals[$currency]['subscribers']++;
        }

        ksort($totals);

        $result = [];

        foreach ($totals as $currency => $total) {
            $result[] = [
                'currency' => $currency,
                'mrr' => $total['mrr'],
                'arr' => bcmul($total['mrr'], '12', self::SCALE),
                'subscribers' => $total['subscribers'],
            ];
        }

        return $result;
    }

    /**
     * Nominal berulang satu langganan dinormalkan ke bulan (2 desimal, dibulatkan setengah ke atas).
     */
    private function monthlyAmount(object $row): string
    {
        $unitPrice = $row->unit_price ?? $row->plan_price;
        $recurring = bcmul(bcadd((string) $unitPrice, '0', self::SCALE), bcadd((string) $row->quantity, '0', self::SCALE), self::WORK_SCALE);
        [$unit, $perInterval] = self::INTERVAL_UNITS[$row->billing_interval] ?? ['month', 1];
        $span = (string) ($perInterval * max(1, (int) $row->billing_interval_count));

        $monthly = $unit === 'month'
            ? bcdiv($recurring, $span, self::WORK_SCALE)
            : bcdiv(bcmul($recurring, self::DAYS_PER_MONTH, self::WORK_SCALE), $span, self::WORK_SCALE);

        return bcadd($monthly, bccomp($monthly, '0', self::WORK_SCALE) >= 0 ? '0.005' : '-0.005', self::SCALE);
    }

    /**
     * @return array{window_days: int, cancelled_in_window: int, base: int, rate_percent: string}
     */
    private function churn(string $asOf, ?int $branchId, ?int $companyId): array
    {
        $from = (new DateTimeImmutable($asOf))->modify('-' . self::CHURN_WINDOW_DAYS . ' days')->format('Y-m-d');

        $cancelled = (int) DB::table('customer_subscriptions')
            ->where('status', 'cancelled')
            ->whereNotNull('cancelled_at')
            ->whereDate('cancelled_at', '>', $from)
            ->whereDate('cancelled_at', '<=', $asOf)
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'branch_id', $branchId, $companyId))
            ->count();

        $retained = (int) DB::table('customer_subscriptions')
            ->whereIn('status', ['active', 'past_due', 'paused'])
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'branch_id', $branchId, $companyId))
            ->count();

        $base = $retained + $cancelled;
        $rate = $base === 0 ? '0.00' : bcdiv(bcmul((string) $cancelled, '100', self::WORK_SCALE), (string) $base, self::SCALE);

        return [
            'window_days' => self::CHURN_WINDOW_DAYS,
            'cancelled_in_window' => $cancelled,
            'base' => $base,
            'rate_percent' => $rate,
        ];
    }

    /**
     * Total tagihan belum lunas per mata uang dan status turunan (`failed` | `pending` | `overdue`).
     *
     * @return list<array{currency: string, status: string, record_count: int, total: string}>
     */
    private function billing(?int $branchId, ?int $companyId): array
    {
        $failed = "(subscription_billing_records.status = 'pending' AND subscription_billing_records.customer_invoice_id IS NULL AND subscription_billing_records.error_message IS NOT NULL)";

        $rows = DB::table('subscription_billing_records')
            ->join('customer_subscriptions', 'customer_subscriptions.id', '=', 'subscription_billing_records.customer_subscription_id')
            ->leftJoin('currencies', 'currencies.id', '=', 'customer_subscriptions.currency_id')
            ->whereIn('subscription_billing_records.status', ['pending', 'overdue'])
            ->tap(fn (Builder $query) => $this->scopeToBranchAndCompany($query, 'subscription_billing_records.branch_id', $branchId, $companyId))
            ->selectRaw("COALESCE(currencies.code, 'IDR') as currency_code")
            ->selectRaw("CASE WHEN {$failed} THEN 'failed' ELSE subscription_billing_records.status END as derived_status")
            ->selectRaw('COUNT(*) as record_count, COALESCE(SUM(subscription_billing_records.total), 0) as total_sum')
            ->groupBy('currency_code', 'derived_status')
            ->orderBy('currency_code')
            ->orderBy('derived_status')
            ->get();

        return $rows->map(fn (object $row): array => [
            'currency' => strtoupper((string) $row->currency_code),
            'status' => (string) $row->derived_status,
            'record_count' => (int) $row->record_count,
            'total' => bcadd((string) $row->total_sum, '0', self::SCALE),
        ])->values()->all();
    }

    /**
     * Batasi ke cabang yang diminta dan/atau perusahaan aktif. Tanpa `$branchId` (user view_all_branches) filter
     * perusahaan tetap berlaku agar agregat tidak pernah melintasi batas perusahaan (fail-closed).
     */
    private function scopeToBranchAndCompany(Builder $query, string $column, ?int $branchId, ?int $companyId): void
    {
        if ($branchId !== null) {
            $query->where($column, $branchId);
        }

        if ($companyId !== null) {
            $query->whereIn($column, DB::table('branches')->where('company_id', $companyId)->select('id'));
        }
    }
}
