<?php

namespace App\Actions\Reports\Concerns;

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AgingDashboard\GetAgingDashboardDataAction;
use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\Models\PostDatedCheck;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Computes Carbon-based aging bucket boundaries (today, 1, 30, 31, 60, 61, 90)
 * and renders cross-DB safe parameterized SQL fragments for AR/AP aging
 * + outstanding reports.
 *
 * Mirrors the pattern used in {@see GetAgingDashboardDataAction}:
 * date math is performed in PHP (UTC Carbon) and injected via prepared
 * statement bindings instead of MariaDB-only `CURDATE()` / `DATEDIFF()` calls.
 */
trait AgingReportBoundaries
{
    /**
     * @return array{today: string, d1: string, d30: string, d31: string, d60: string, d61: string, d90: string}
     */
    protected function agingBoundaries(?string $asOfDate = null): array
    {
        $today = $asOfDate !== null && $asOfDate !== ''
            ? Carbon::parse($asOfDate)->startOfDay()
            : Carbon::today();

        return [
            'today' => $today->toDateString(),
            'd1' => $today->copy()->subDays(1)->toDateString(),
            'd30' => $today->copy()->subDays(30)->toDateString(),
            'd31' => $today->copy()->subDays(31)->toDateString(),
            'd60' => $today->copy()->subDays(60)->toDateString(),
            'd61' => $today->copy()->subDays(61)->toDateString(),
            'd90' => $today->copy()->subDays(90)->toDateString(),
        ];
    }

    /**
     * Sisa AR per tanggal as_of: grand_total - credit note bertanggal <= as_of
     * - pelunasan posted bertanggal <= as_of (alokasi + diskon terjurnal + PPh berslip)
     * - giro mundur AR yang berlaku per as_of - uang muka yang dipakai per as_of.
     * Dipakai bersama oleh aging dan outstanding agar basis historisnya sama.
     * Tanggal berasal dari Carbon::toDateString(), aman disisipkan sebagai literal.
     */
    protected function historicalArDueSql(string $invoiceAlias, string $asOfDate): string
    {
        return "({$invoiceAlias}.grand_total"
            . ' - ' . $this->historicalCreditNoteSql($invoiceAlias, $asOfDate)
            . ' - ' . $this->historicalReceivedSql($invoiceAlias, $asOfDate)
            . ' - ' . $this->historicalDownPaymentSql($invoiceAlias, $asOfDate) . ')';
    }

    /**
     * Sisa AR dalam base IDR per as_of (mode `currency_mode=base`). Setiap komponen dikali kurs
     * dokumen, sehingga dokumen IDR (kurs 1) dan valas dapat dijumlahkan. Varian original tidak berubah.
     */
    protected function historicalArDueBaseSql(string $invoiceAlias, string $asOfDate): string
    {
        $rate = "{$invoiceAlias}.exchange_rate";
        $grand = $this->grandTotalBaseSql($invoiceAlias, 'grand_total', 'base_grand_total', $rate);

        return "({$grand}"
            . ' - ' . $this->scaleToBaseSql($this->historicalCreditNoteSql($invoiceAlias, $asOfDate), $rate)
            . ' - ' . $this->scaleToBaseSql($this->historicalReceivedSql($invoiceAlias, $asOfDate), $rate)
            . ' - ' . $this->scaleToBaseSql($this->historicalDownPaymentSql($invoiceAlias, $asOfDate), $rate) . ')';
    }

    /**
     * Sisa AP dalam base IDR per as_of (mode `currency_mode=base`).
     */
    protected function historicalApDueBaseSql(string $billAlias, string $asOfDate): string
    {
        $rate = "{$billAlias}.exchange_rate";
        $grand = $this->grandTotalBaseSql($billAlias, 'grand_total', 'base_grand_total', $rate);

        return "({$grand}"
            . ' - ' . $this->scaleToBaseSql($this->historicalApPaidSql($billAlias, $asOfDate), $rate) . ')';
    }

    /**
     * Pembungkus skala: `value * COALESCE(rate, 1)`.
     */
    protected function scaleToBaseSql(string $valueSql, string $rateSql): string
    {
        return "({$valueSql} * COALESCE({$rateSql}, 1))";
    }

    /**
     * Pelunasan/credit note yang sudah dikali kurs dokumen (kolom `ci.exchange_rate`).
     */
    protected function scaleToBaseReportSql(string $valueSql): string
    {
        return $this->scaleToBaseSql($valueSql, 'ci.exchange_rate');
    }

    /**
     * Pelunasan AR historis per as_of: receipt posted (alokasi + diskon terjurnal + PPh berslip)
     * ditambah alokasi giro mundur AR yang berlaku per as_of.
     */
    protected function historicalReceivedSql(string $invoiceAlias, string $asOfDate): string
    {
        $posted = "'" . implode("','", SyncArReceiptAllocationsAction::POSTED_STATUSES) . "'";
        $asOf = "'" . Carbon::parse($asOfDate)->toDateString() . "'";
        $discountAccount = "'" . PostArReceiptJournalAction::AR_DISCOUNT_ACCOUNT_CODE . "'";

        // Diskon hanya ikut bila jurnal receipt memuat baris akun diskon (#437). Data lama
        // yang diskonnya tersimpan tetapi tidak terjurnal tidak mengurangi sisa.
        // PPh yang mengurangi AR di jurnal 11200 adalah alokasi berslip (lihat PostArReceiptJournalAction).
        $receiptSql = 'COALESCE((SELECT SUM(ara.allocated_amount'
            . ' + CASE WHEN EXISTS (SELECT 1 FROM journal_entry_lines jel'
            . ' JOIN accounts acc ON acc.id = jel.account_id'
            . ' WHERE jel.journal_entry_id = arr.journal_entry_id'
            . " AND acc.code = {$discountAccount}) THEN ara.discount_given ELSE 0 END"
            . ' + CASE WHEN ara.withholding_tax_slip_id IS NOT NULL THEN ara.withholding_amount ELSE 0 END)'
            . ' FROM ar_receipt_allocations ara'
            . ' JOIN ar_receipts arr ON arr.id = ara.ar_receipt_id'
            . " WHERE ara.customer_invoice_id = {$invoiceAlias}.id"
            . " AND arr.status IN ({$posted})"
            . " AND arr.receipt_date <= {$asOf}), 0)";

        return '(' . $receiptSql . ' + ' . $this->historicalCheckReceivedSql($invoiceAlias, $asOfDate) . ')';
    }

    /**
     * Alokasi giro mundur AR yang mengurangi 11200 per tanggal as_of.
     * Aturan tanggal (kolom nyata post_dated_checks, sama dengan tanggal jurnal GL):
     * dihitung sejak issue_date (tanggal jurnal tahap 1 Dr 11150 / Cr 11200 sekaligus tanggal
     * amount_received faktur bertambah) sampai bounced_date (tanggal jurnal pembalik tahap 3),
     * jadi inklusif issue_date <= as_of dan eksklusif bounced_date > as_of. Setor kliring
     * (deposited_at) dan pencairan (cleared_date) tidak mengubah 11200 (11150 ke bank).
     * Giro cancelled tidak pernah mengurangi 11200.
     */
    protected function historicalCheckReceivedSql(string $invoiceAlias, string $asOfDate): string
    {
        $asOf = "'" . Carbon::parse($asOfDate)->toDateString() . "'";
        $direction = "'" . PostDatedCheck::DIRECTION_RECEIVABLE . "'";
        $cancelled = "'" . PostDatedCheck::STATUS_CANCELLED . "'";

        return 'COALESCE((SELECT SUM(pda.allocated_amount) FROM post_dated_check_allocations pda'
            . ' JOIN post_dated_checks pdc ON pdc.id = pda.post_dated_check_id'
            . " WHERE pda.customer_invoice_id = {$invoiceAlias}.id"
            . " AND pdc.direction = {$direction}"
            . " AND pdc.status <> {$cancelled}"
            . " AND pdc.issue_date <= {$asOf}"
            . " AND (pdc.bounced_date IS NULL OR pdc.bounced_date > {$asOf})), 0)";
    }

    /**
     * Credit note AR yang sudah applied dan bertanggal <= as_of. Konsisten dengan
     * amount_due tersimpan: credit note confirmed yang belum applied tidak mengurangi sisa.
     */
    protected function historicalCreditNoteSql(string $invoiceAlias, string $asOfDate): string
    {
        $asOf = "'" . Carbon::parse($asOfDate)->toDateString() . "'";

        return 'COALESCE((SELECT SUM(cn.grand_total) FROM credit_notes cn'
            . " WHERE cn.customer_invoice_id = {$invoiceAlias}.id"
            . " AND cn.status = 'applied'"
            . " AND cn.credit_note_date <= {$asOf}), 0)";
    }

    /**
     * Uang muka yang dipakai untuk faktur per as_of (#2097). Terhitung sejak tanggal pemakaian sampai sehari sebelum
     * dibalik, sama dengan tanggal kedua jurnalnya, jadi sisanya tetap cocok dengan saldo 11200.
     */
    protected function historicalDownPaymentSql(string $invoiceAlias, string $asOfDate): string
    {
        $asOf = "'" . Carbon::parse($asOfDate)->toDateString() . "'";

        return 'COALESCE((SELECT SUM(cda.amount) FROM customer_down_payment_allocations cda'
            . " WHERE cda.customer_invoice_id = {$invoiceAlias}.id"
            . " AND cda.application_date <= {$asOf}"
            . " AND (cda.reversal_date IS NULL OR cda.reversal_date > {$asOf})), 0)";
    }

    /**
     * Sisa AP per tanggal as_of: grand_total - pelunasan posted bertanggal
     * payment_date <= as_of (alokasi + diskon). Pola sama dengan historicalArDueSql.
     */
    protected function historicalApDueSql(string $billAlias, string $asOfDate): string
    {
        return "({$billAlias}.grand_total - " . $this->historicalApPaidSql($billAlias, $asOfDate) . ')';
    }

    /**
     * Pelunasan AP (alokasi + diskon) posted bertanggal <= as_of, dalam mata uang bill.
     */
    protected function historicalApPaidSql(string $billAlias, string $asOfDate): string
    {
        $posted = "'" . implode("','", SyncApPaymentAllocationsAction::POSTED_STATUSES) . "'";
        $asOf = "'" . Carbon::parse($asOfDate)->toDateString() . "'";
        $discountAccount = "'" . PostApPaymentJournalAction::AP_DISCOUNT_ACCOUNT_CODE . "'";

        // Diskon hanya ikut bila jurnal payment memuat baris akun diskon (#437).
        return 'COALESCE((SELECT SUM(apa.allocated_amount'
            . ' + CASE WHEN EXISTS (SELECT 1 FROM journal_entry_lines jel'
            . ' JOIN accounts acc ON acc.id = jel.account_id'
            . ' WHERE jel.journal_entry_id = app.journal_entry_id'
            . " AND acc.code = {$discountAccount}) THEN apa.discount_taken ELSE 0 END)"
            . ' FROM ap_payment_allocations apa'
            . ' JOIN ap_payments app ON app.id = apa.ap_payment_id'
            . " WHERE apa.supplier_bill_id = {$billAlias}.id"
            . " AND app.status IN ({$posted})"
            . " AND app.payment_date <= {$asOf}), 0)";
    }

    /**
     * Default AR-style aliases: aging_current, aging_1_30, aging_31_60, aging_61_90, aging_over_90.
     * Pair with {@see agingBucketBindings()} when calling selectRaw().
     */
    protected function agingBucketSelectSql(string $tableAlias, ?string $dueSql = null): string
    {
        return $this->agingBucketSelectSqlWithAliases($tableAlias, [
            'current' => 'aging_current',
            '1_30' => 'aging_1_30',
            '31_60' => 'aging_31_60',
            '61_90' => 'aging_61_90',
            'over_90' => 'aging_over_90',
        ], $dueSql);
    }

    /**
     * Renders the aging bucket CASE expressions with caller-provided column aliases
     * so consumers that need a different output shape (e.g. AP uses
     * `current_amount`, `days_1_30`, etc.) can share the same SQL logic without
     * forcing an API contract change. Pair with {@see agingBucketBindings()}.
     *
     * @param  array{current: string, '1_30': string, '31_60': string, '61_90': string, over_90: string}  $aliases
     */
    protected function agingBucketSelectSqlWithAliases(
        string $tableAlias,
        array $aliases,
        ?string $dueSql = null,
    ): string {
        $aCurrent = $aliases['current'];
        $a1_30 = $aliases['1_30'];
        $a31_60 = $aliases['31_60'];
        $a61_90 = $aliases['61_90'];
        $aOver90 = $aliases['over_90'];
        $due = $dueSql ?? "{$tableAlias}.amount_due";

        return "CASE WHEN {$tableAlias}.due_date >= ?"
            . " THEN {$due} ELSE 0 END as {$aCurrent},"
            . " CASE WHEN {$tableAlias}.due_date BETWEEN ? AND ?"
            . " THEN {$due} ELSE 0 END as {$a1_30},"
            . " CASE WHEN {$tableAlias}.due_date BETWEEN ? AND ?"
            . " THEN {$due} ELSE 0 END as {$a31_60},"
            . " CASE WHEN {$tableAlias}.due_date BETWEEN ? AND ?"
            . " THEN {$due} ELSE 0 END as {$a61_90},"
            . " CASE WHEN {$tableAlias}.due_date < ?"
            . " THEN {$due} ELSE 0 END as {$aOver90}";
    }

    /**
     * @param  array{
     *     today: string, d1: string, d30: string, d31: string, d60: string, d61: string, d90: string
     * }  $boundaries
     * @return list<string>
     */
    protected function agingBucketBindings(array $boundaries): array
    {
        return [
            $boundaries['today'],
            $boundaries['d30'], $boundaries['d1'],
            $boundaries['d60'], $boundaries['d31'],
            $boundaries['d90'], $boundaries['d61'],
            $boundaries['d90'],
        ];
    }

    /**
     * Total dokumen dalam base IDR: `base_grand_total` bila terisi (snapshot posting), selain itu
     * `grand_total * COALESCE(exchange_rate, 1)`. Fallback tidak boleh membiarkan nilai valas mentah.
     */
    protected function grandTotalBaseSql(string $alias, string $grandColumn, string $baseColumn, string $rateSql): string
    {
        return "COALESCE({$alias}.{$baseColumn}, "
            . $this->scaleToBaseSql("{$alias}.{$grandColumn}", $rateSql) . ')';
    }

    /**
     * Menggabungkan komponen pelunasan AR historis sebagai 4 derived table yang sudah
     * diagregasi per faktur (GROUP BY customer_invoice_id) lewat LEFT JOIN satu kali per baris.
     * Semantik filter tanggal/status/PPh/slip/giro identik dengan metode scalar SQL di atas.
     *
     * Kolom hasil join dengan prefix yang diberikan:
     * - `{p}rc.received_total`  : alokasi receipt + diskon terjurnal + PPh berslip (status posted, receipt_date <= as_of)
     * - `{p}chk.check_total`    : alokasi giro receivable yang berlaku per as_of
     * - `{p}cn.credit_note_total`: credit note status applied dengan credit_note_date <= as_of
     * - `{p}dp.dp_total`        : uang muka terpakai antara application_date dan reversal_date
     *
     * Dipakai bersama oleh aging report dan dashboard agar ekspresi sisa cukup merujuk kolom join
     * (tanpa subquery berkorelasi yang diulang di setiap bucket CASE dan WHERE).
     */
    protected function joinHistoricalArComponents(Builder $query, string $invoiceAlias, string $asOfDate, string $prefix): void
    {
        $asOf = Carbon::parse($asOfDate)->toDateString();

        $receipts = DB::table('ar_receipt_allocations as ara')
            ->join('ar_receipts as arr', 'arr.id', '=', 'ara.ar_receipt_id')
            ->whereIn('arr.status', SyncArReceiptAllocationsAction::POSTED_STATUSES)
            ->whereDate('arr.receipt_date', '<=', $asOf)
            ->groupBy('ara.customer_invoice_id')
            ->select('ara.customer_invoice_id')
            ->selectRaw(
                'SUM(ara.allocated_amount'
                . ' + CASE WHEN EXISTS (SELECT 1 FROM journal_entry_lines jel'
                . ' JOIN accounts acc ON acc.id = jel.account_id'
                . ' WHERE jel.journal_entry_id = arr.journal_entry_id'
                . ' AND acc.code = ?) THEN ara.discount_given ELSE 0 END'
                . ' + CASE WHEN ara.withholding_tax_slip_id IS NOT NULL THEN ara.withholding_amount ELSE 0 END) AS received_total',
                [PostArReceiptJournalAction::AR_DISCOUNT_ACCOUNT_CODE],
            );

        $checks = DB::table('post_dated_check_allocations as pda')
            ->join('post_dated_checks as pdc', 'pdc.id', '=', 'pda.post_dated_check_id')
            ->where('pdc.direction', PostDatedCheck::DIRECTION_RECEIVABLE)
            ->where('pdc.status', '<>', PostDatedCheck::STATUS_CANCELLED)
            ->whereDate('pdc.issue_date', '<=', $asOf)
            ->where(function (Builder $q) use ($asOf): void {
                $q->whereNull('pdc.bounced_date')->orWhereDate('pdc.bounced_date', '>', $asOf);
            })
            ->groupBy('pda.customer_invoice_id')
            ->select('pda.customer_invoice_id')
            ->selectRaw('SUM(pda.allocated_amount) AS check_total');

        $creditNotes = DB::table('credit_notes as cn')
            ->where('cn.status', 'applied')
            ->whereDate('cn.credit_note_date', '<=', $asOf)
            ->groupBy('cn.customer_invoice_id')
            ->select('cn.customer_invoice_id')
            ->selectRaw('SUM(cn.grand_total) AS credit_note_total');

        $downPayments = DB::table('customer_down_payment_allocations as cda')
            ->whereDate('cda.application_date', '<=', $asOf)
            ->where(function (Builder $q) use ($asOf): void {
                $q->whereNull('cda.reversal_date')->orWhereDate('cda.reversal_date', '>', $asOf);
            })
            ->groupBy('cda.customer_invoice_id')
            ->select('cda.customer_invoice_id')
            ->selectRaw('SUM(cda.amount) AS dp_total');

        $query
            ->leftJoinSub($receipts, "{$prefix}rc", "{$prefix}rc.customer_invoice_id", '=', "{$invoiceAlias}.id")
            ->leftJoinSub($checks, "{$prefix}chk", "{$prefix}chk.customer_invoice_id", '=', "{$invoiceAlias}.id")
            ->leftJoinSub($creditNotes, "{$prefix}cn", "{$prefix}cn.customer_invoice_id", '=', "{$invoiceAlias}.id")
            ->leftJoinSub($downPayments, "{$prefix}dp", "{$prefix}dp.customer_invoice_id", '=', "{$invoiceAlias}.id");
    }

    /**
     * Total pelunasan AR historis (receipt + giro) dalam mata uang dokumen dari kolom join
     * hasil {@see joinHistoricalArComponents()}.
     */
    protected function joinedArReceivedOriginalSql(string $prefix): string
    {
        return '(COALESCE(' . $prefix . 'rc.received_total, 0) + COALESCE(' . $prefix . 'chk.check_total, 0))';
    }

    /**
     * Ekspresi sisa AR historis murni dari kolom join (tanpa subquery berkorelasi).
     * Rumus skala base identik dengan historicalArDueBaseSql().
     */
    protected function joinedArDueSql(string $invoiceAlias, string $prefix, bool $isBase): string
    {
        $rate = "{$invoiceAlias}.exchange_rate";
        $cn = "COALESCE({$prefix}cn.credit_note_total, 0)";
        $received = $this->joinedArReceivedOriginalSql($prefix);
        $dp = "COALESCE({$prefix}dp.dp_total, 0)";

        if ($isBase) {
            $grand = $this->grandTotalBaseSql($invoiceAlias, 'grand_total', 'base_grand_total', $rate);

            return "({$grand}"
                . ' - ' . $this->scaleToBaseSql($cn, $rate)
                . ' - ' . $this->scaleToBaseSql($received, $rate)
                . ' - ' . $this->scaleToBaseSql($dp, $rate) . ')';
        }

        return "({$invoiceAlias}.grand_total - {$cn} - {$received} - {$dp})";
    }

    /**
     * Menggabungkan komponen pembayaran AP historis sebagai derived table per bill.
     * Kolom hasil: `{p}paid.paid_total` (alokasi + diskon terjurnal pada payment posted <= as_of).
     */
    protected function joinHistoricalApPaidComponent(Builder $query, string $billAlias, string $asOfDate, string $prefix): void
    {
        $asOf = Carbon::parse($asOfDate)->toDateString();

        $payments = DB::table('ap_payment_allocations as apa')
            ->join('ap_payments as app', 'app.id', '=', 'apa.ap_payment_id')
            ->whereIn('app.status', SyncApPaymentAllocationsAction::POSTED_STATUSES)
            ->whereDate('app.payment_date', '<=', $asOf)
            ->groupBy('apa.supplier_bill_id')
            ->select('apa.supplier_bill_id')
            ->selectRaw(
                'SUM(apa.allocated_amount'
                . ' + CASE WHEN EXISTS (SELECT 1 FROM journal_entry_lines jel'
                . ' JOIN accounts acc ON acc.id = jel.account_id'
                . ' WHERE jel.journal_entry_id = app.journal_entry_id'
                . ' AND acc.code = ?) THEN apa.discount_taken ELSE 0 END) AS paid_total',
                [PostApPaymentJournalAction::AP_DISCOUNT_ACCOUNT_CODE],
            );

        $query->leftJoinSub($payments, "{$prefix}paid", "{$prefix}paid.supplier_bill_id", '=', "{$billAlias}.id");
    }

    /**
     * Ekspresi sisa AP historis murni dari kolom join (tanpa subquery berkorelasi).
     */
    protected function joinedApDueSql(string $billAlias, string $prefix, bool $isBase): string
    {
        $rate = "{$billAlias}.exchange_rate";
        $paid = "COALESCE({$prefix}paid.paid_total, 0)";

        if ($isBase) {
            $grand = $this->grandTotalBaseSql($billAlias, 'grand_total', 'base_grand_total', $rate);

            return "({$grand} - " . $this->scaleToBaseSql($paid, $rate) . ')';
        }

        return "({$billAlias}.grand_total - {$paid})";
    }
}
