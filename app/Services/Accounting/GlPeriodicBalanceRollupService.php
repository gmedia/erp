<?php

namespace App\Services\Accounting;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AccountingBook;
use App\Models\PeriodClosing;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Rollup saldo periodik GL per lapis buku (T9C-PR1, #1685).
 *
 * Total jurnal reguler dan jurnal penutup tahunan dipisahkan per `book_code` sehingga
 * laporan buku `extension` (mis. `IFRS` = `STATUTORY` + delta `IFRS`) dapat membaca
 * rollup bulan tertutup tanpa memindai ulang `journal_entry_lines` 50 juta baris.
 * Semua penjumlahan uang memakai BCMath skala 2 (tanpa float).
 */
class GlPeriodicBalanceRollupService
{
    private const SCALE = 2;

    private static function normalizeDecimal(mixed $value): string
    {
        return bcadd('0.00', (string) ($value ?? '0'), self::SCALE);
    }

    /**
     * Bangun ulang rollup satu periode untuk satu lapis buku.
     *
     * @return int jumlah baris `account_balances` yang di-upsert
     */
    public function rebuildPeriod(
        int $companyId,
        int $fiscalYearId,
        int $periodYear,
        int $periodMonth,
        string $bookCode = AccountingBook::CODE_STATUTORY,
    ): int {
        $normalizedBookCode = BookQueryScope::normalizeBookCode($bookCode);

        $periodStart = Carbon::create($periodYear, $periodMonth, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->addMonth();

        $closingCase = "CASE WHEN journal_entries.journal_type = 'closing'"
            . " OR journal_entries.entry_number LIKE 'CL-%'"
            . " OR journal_entries.entry_number LIKE '%-CL-%'"
            . ' THEN 1 ELSE 0 END';

        $baseQuery = static fn () => DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.entry_date', '>=', $periodStart->toDateString())
            ->where('journal_entries.entry_date', '<', $periodEnd->toDateString())
            ->tap(static fn ($query) => CompanyQueryScope::applyColumn(
                $query,
                'journal_entries.company_id',
                $companyId,
            ))
            ->tap(static fn ($query) => BookQueryScope::applyLayerOnly(
                $query,
                'journal_entries.book_code',
                $normalizedBookCode,
            ));

        $aggregated = [];

        foreach ([0 => 'regular', 1 => 'closing'] as $isClosing => $prefix) {
            $rows = $baseQuery()
                ->whereRaw("{$closingCase} = {$isClosing}")
                ->groupBy('journal_entry_lines.account_id')
                ->select('journal_entry_lines.account_id')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) AS debit_total')
                ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) AS credit_total')
                ->get();

            foreach ($rows as $row) {
                $accountId = (int) $row->account_id;

                if (! isset($aggregated[$accountId])) {
                    $aggregated[$accountId] = [
                        'regular_debit_total' => '0.00',
                        'regular_credit_total' => '0.00',
                        'closing_debit_total' => '0.00',
                        'closing_credit_total' => '0.00',
                    ];
                }

                $debitKey = $prefix . '_debit_total';
                $creditKey = $prefix . '_credit_total';

                $aggregated[$accountId][$debitKey] = bcadd(
                    $aggregated[$accountId][$debitKey],
                    self::normalizeDecimal($row->debit_total),
                    self::SCALE,
                );
                $aggregated[$accountId][$creditKey] = bcadd(
                    $aggregated[$accountId][$creditKey],
                    self::normalizeDecimal($row->credit_total),
                    self::SCALE,
                );
            }
        }

        $accountIds = Account::query()
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $allAccountIds = array_values(array_unique([
            ...$accountIds,
            ...array_keys($aggregated),
        ]));

        $existingRows = AccountBalance::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('book_code', $normalizedBookCode)
            ->where('period_year', $periodYear)
            ->where('period_month', $periodMonth)
            ->tap(static fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->get()
            ->keyBy('account_id');

        $previousClosingByAccount = $this->previousClosingBalances(
            $companyId,
            $fiscalYearId,
            $normalizedBookCode,
            $periodYear,
            $periodMonth,
        );

        $timestamp = now();
        $upserted = 0;

        DB::transaction(function () use (
            $allAccountIds,
            $aggregated,
            $existingRows,
            $previousClosingByAccount,
            $companyId,
            $normalizedBookCode,
            $fiscalYearId,
            $periodYear,
            $periodMonth,
            $timestamp,
            &$upserted,
        ): void {
            foreach ($allAccountIds as $accountId) {
                $totals = $aggregated[$accountId] ?? [
                    'regular_debit_total' => '0.00',
                    'regular_credit_total' => '0.00',
                    'closing_debit_total' => '0.00',
                    'closing_credit_total' => '0.00',
                ];

                $regularDebit = $totals['regular_debit_total'];
                $regularCredit = $totals['regular_credit_total'];
                $closingDebit = $totals['closing_debit_total'];
                $closingCredit = $totals['closing_credit_total'];

                $debitTotal = bcadd($regularDebit, $closingDebit, self::SCALE);
                $creditTotal = bcadd($regularCredit, $closingCredit, self::SCALE);
                $movement = bcsub($debitTotal, $creditTotal, self::SCALE);

                $existing = $existingRows->get($accountId);
                $opening = $existing !== null
                    ? self::normalizeDecimal($existing->opening_balance)
                    : ($previousClosingByAccount[$accountId] ?? '0.00');
                $closingBalance = bcadd($opening, $movement, self::SCALE);

                AccountBalance::query()->updateOrCreate(
                    [
                        'company_id' => $companyId,
                        'book_code' => $normalizedBookCode,
                        'account_id' => $accountId,
                        'fiscal_year_id' => $fiscalYearId,
                        'period_month' => $periodMonth,
                        'period_year' => $periodYear,
                    ],
                    [
                        'opening_balance' => $opening,
                        'debit_total' => $debitTotal,
                        'credit_total' => $creditTotal,
                        'regular_debit_total' => $regularDebit,
                        'regular_credit_total' => $regularCredit,
                        'closing_debit_total' => $closingDebit,
                        'closing_credit_total' => $closingCredit,
                        'closing_balance' => $closingBalance,
                        'movement' => $movement,
                        'last_recalculated_at' => $timestamp,
                    ],
                );

                $upserted++;
            }
        });

        return $upserted;
    }

    /**
     * Baca total rollup untuk rentang bulan kalender yang seluruhnya sudah ditutup.
     *
     * Mengembalikan null (pemanggil jatuh ke `journal_entry_lines`) bila filter dimensi
     * diminta, rentang tidak sejajar bulan penuh, ada bulan/lapis yang belum ditutup,
     * atau rollup tidak ada/basi. Rollup bersifat level perusahaan saja.
     *
     * @return array<int, array{debit_total: string, credit_total: string}>|null
     */
    public function readClosedRangeTotals(
        int $companyId,
        int $fiscalYearId,
        string $startDate,
        string $endDate,
        string $bookCode = AccountingBook::CODE_STATUTORY,
        bool $excludeClosingEntries = false,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
    ): ?array {
        if ($branchId !== null || $departmentId !== null || $withoutDepartment) {
            return null;
        }

        $months = $this->wholeCalendarMonths($startDate, $endDate);

        if ($months === null) {
            return null;
        }

        try {
            $layerBookCodes = BookQueryScope::resolveConstituentBooks($companyId, $bookCode);
        } catch (InvalidArgumentException) {
            return null;
        }

        $normalizedLayers = array_values(array_unique(array_map(
            static fn (string $code): string => BookQueryScope::normalizeBookCode($code),
            $layerBookCodes,
        )));

        $totals = [];

        foreach ($normalizedLayers as $layerBookCode) {
            foreach ($months as [$year, $month]) {
                $closing = PeriodClosing::query()
                    ->where('fiscal_year_id', $fiscalYearId)
                    ->where('book_code', $layerBookCode)
                    ->where('period_year', $year)
                    ->where('period_month', $month)
                    ->where('status', 'closed')
                    ->tap(static fn ($query) => CompanyQueryScope::apply($query, $companyId))
                    ->orderByDesc('closed_at')
                    ->first();

                if (! $closing instanceof PeriodClosing || $closing->closed_at === null) {
                    return null;
                }

                $balances = AccountBalance::query()
                    ->where('fiscal_year_id', $fiscalYearId)
                    ->where('book_code', $layerBookCode)
                    ->where('period_year', $year)
                    ->where('period_month', $month)
                    ->tap(static fn ($query) => CompanyQueryScope::apply($query, $companyId))
                    ->get();

                if ($balances->isEmpty()) {
                    return null;
                }

                foreach ($balances as $balance) {
                    if ($balance->last_recalculated_at === null
                        || $balance->last_recalculated_at->lt($closing->closed_at)) {
                        return null;
                    }

                    $accountId = (int) $balance->account_id;

                    if (! isset($totals[$accountId])) {
                        $totals[$accountId] = [
                            'debit_total' => '0.00',
                            'credit_total' => '0.00',
                        ];
                    }

                    if ($excludeClosingEntries) {
                        $debit = self::normalizeDecimal($balance->regular_debit_total);
                        $credit = self::normalizeDecimal($balance->regular_credit_total);
                    } else {
                        $debit = self::normalizeDecimal($balance->debit_total);
                        $credit = self::normalizeDecimal($balance->credit_total);
                    }

                    $totals[$accountId]['debit_total'] = bcadd(
                        $totals[$accountId]['debit_total'],
                        $debit,
                        self::SCALE,
                    );
                    $totals[$accountId]['credit_total'] = bcadd(
                        $totals[$accountId]['credit_total'],
                        $credit,
                        self::SCALE,
                    );
                }
            }
        }

        return array_filter(
            $totals,
            static fn (array $row): bool => bccomp($row['debit_total'], '0.00', self::SCALE) !== 0
                || bccomp($row['credit_total'], '0.00', self::SCALE) !== 0,
        );
    }

    /**
     * Batalkan rollup yang terdampak pembukaan kembali periode.
     *
     * Buku `leading` (termasuk `STATUTORY`) membatalkan seluruh lapis buku pada periode
     * tersebut karena buku extension bergantung pada buku dasarnya. Penutupan tahunan
     * (`period_month` null) membatalkan seluruh tahun fiskal.
     */
    public function invalidateForClosing(PeriodClosing $periodClosing): int
    {
        $companyId = $periodClosing->company_id !== null
            ? (int) $periodClosing->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        $bookCode = BookQueryScope::normalizeBookCode($periodClosing->book_code);

        $query = AccountBalance::query()
            ->where('fiscal_year_id', $periodClosing->fiscal_year_id)
            ->tap(static fn ($inner) => CompanyQueryScope::applyColumn(
                $inner,
                'account_balances.company_id',
                $companyId,
            ));

        if ($periodClosing->period_month !== null) {
            $query->where('period_year', $periodClosing->period_year)
                ->where('period_month', $periodClosing->period_month);
        }

        if (! $this->isLeadingBook($companyId, $bookCode)) {
            $query->where('book_code', $bookCode);
        }

        return $query->update(['last_recalculated_at' => null]);
    }

    /**
     * @return array<int, string>
     */
    private function previousClosingBalances(
        int $companyId,
        int $fiscalYearId,
        string $bookCode,
        int $periodYear,
        int $periodMonth,
    ): array {
        $rows = AccountBalance::query()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('book_code', $bookCode)
            ->where(function ($query) use ($periodYear, $periodMonth): void {
                $query->where('period_year', '<', $periodYear)
                    ->orWhere(function ($inner) use ($periodYear, $periodMonth): void {
                        $inner->where('period_year', $periodYear)
                            ->where('period_month', '<', $periodMonth);
                    });
            })
            ->tap(static fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->get(['account_id', 'closing_balance']);

        $balances = [];

        foreach ($rows as $row) {
            $accountId = (int) $row->account_id;

            if (! array_key_exists($accountId, $balances)) {
                $balances[$accountId] = self::normalizeDecimal($row->closing_balance);
            }
        }

        return $balances;
    }

    /**
     * @return list<array{0: int, 1: int}>|null
     */
    private function wholeCalendarMonths(string $startDate, string $endDate): ?array
    {
        try {
            $start = Carbon::createFromFormat('Y-m-d', $startDate)->startOfDay();
            $end = Carbon::createFromFormat('Y-m-d', $endDate)->startOfDay();
        } catch (Throwable) {
            return null;
        }

        if ($start->toDateString() !== $startDate || $end->toDateString() !== $endDate) {
            return null;
        }

        if ($start->day !== 1 || $end->day !== $end->daysInMonth || $start->gt($end)) {
            return null;
        }

        $months = [];
        $cursor = $start->copy()->startOfMonth();
        $lastMonth = $end->copy()->startOfMonth();

        while ($cursor->lte($lastMonth)) {
            $months[] = [(int) $cursor->year, (int) $cursor->month];
            $cursor->addMonth();
        }

        return $months === [] ? null : $months;
    }

    private function isLeadingBook(?int $companyId, string $bookCode): bool
    {
        if ($bookCode === AccountingBook::CODE_STATUTORY) {
            return true;
        }

        $query = AccountingBook::query()->where('code', $bookCode);

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        $book = $query->first();

        return $book instanceof AccountingBook && $book->ledger_mode === AccountingBook::MODE_LEADING;
    }
}
