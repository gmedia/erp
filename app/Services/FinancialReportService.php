<?php

namespace App\Services;

use App\Actions\AccountingPosting\PostAssetDisposalJournalAction;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntryLine;
use App\Models\Setting;
use App\Services\Accounting\OpeningBalanceReader;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

class FinancialReportService
{
    private const CLOSING_JOURNAL_TYPE = 'closing';

    /**
     * Memo koleksi akun ber-saldo hanya untuk satu batch action (mis. financial dashboard).
     * Bukan properti static dan selalu dibersihkan lewat endPostedSumsMemoScope() di finally.
     *
     * @var array<string, Collection<int, Account>>
     */
    private array $postedSumsMemo = [];

    private int $postedSumsMemoDepth = 0;

    public function __construct(
        private readonly OpeningBalanceReader $openingBalances,
    ) {}

    public function beginPostedSumsMemoScope(): void
    {
        if ($this->postedSumsMemoDepth === 0) {
            $this->postedSumsMemo = [];
        }

        $this->postedSumsMemoDepth++;
    }

    public function endPostedSumsMemoScope(): void
    {
        if ($this->postedSumsMemoDepth > 0) {
            $this->postedSumsMemoDepth--;
        }

        if ($this->postedSumsMemoDepth === 0) {
            $this->postedSumsMemo = [];
        }
    }

    /**
     * Get Trial Balance Report
     */
    public function getTrialBalance(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return [];
        }

        /** @var Collection<int, Account> $accounts */
        $accounts = $this->accountsWithPostedSums($coaVersion->id, $fiscalYearId, $branchId, companyId: $companyId, bookCode: $bookCode)
            ->orderBy('code')
            ->get();
        $accounts = $this->withOpeningBalances($accounts, $coaVersion, $branchId, $companyId, $bookCode);

        return $this->mapAccountsWithNetMovement(
            $accounts,
            fn (Account $account, float $debit, float $credit, float $netDebit, float $netCredit) => [
                ...$this->baseAccountPayload($account),
                'debit' => $netDebit,
                'credit' => $netCredit,
                'raw_debit' => $debit,
                'raw_credit' => $credit,
            ]
        );
    }

    /**
     * Total trial balance untuk kartu ringkasan: jumlah debit dan kredit net per
     * akun pada jurnal posted, mengikuti filter cabang. Bentuk `report` (list)
     * tidak berubah; total ini hanya dipasok ke EvaluateReportSectionsAction.
     *
     * @return array{total_debit: float, total_credit: float}
     */
    public function getTrialBalanceTotals(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        return $this->sumTrialBalanceTotals($this->getTrialBalance($fiscalYearId, $branchId, $companyId, $bookCode));
    }

    /**
     * Sum debit/credit from already-built trial balance rows. Callers that
     * already hold the report avoid re-running the account query.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{total_debit: float, total_credit: float}
     */
    public function sumTrialBalanceTotals(array $rows): array
    {
        return [
            'total_debit' => round((float) array_sum(array_column($rows, 'debit')), 2),
            'total_credit' => round((float) array_sum(array_column($rows, 'credit')), 2),
        ];
    }

    public function getCashFlow(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return [];
        }

        $cashIds = Account::query()
            ->where('coa_version_id', $coaVersion->id)
            ->where('is_cash_flow', true)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $accounts = $this->accountsWithPostedSums($coaVersion->id, $fiscalYearId, $branchId, null, false, true, $companyId, $bookCode, $cashIds)
            ->where('is_cash_flow', true)
            ->orderBy('code')
            ->get();

        return $this->mapAccountsWithNetMovement(
            $accounts,
            fn (Account $account, float $debit, float $credit, float $netDebit, float $netCredit) => [
                ...$this->baseAccountPayload($account),
                // Arus kas bruto: debit = kas masuk, kredit = kas keluar, agar
                // pembayaran AP tetap terlihat walau ada penerimaan (W6-06).
                'inflow' => $debit,
                'outflow' => $credit,
            ]
        );
    }

    /**
     * Total arus kas untuk ringkasan laporan (dipakai config cash_flow).
     *
     * @param  array<int, array<string, mixed>>|null  $rows  Rows dari getCashFlow() bila sudah dihitung.
     * @return array{cash_inflow: float, cash_outflow: float, net_change: float,
     *     operating_cash_flow: float, investing_cash_flow: float, financing_cash_flow: float}
     */
    public function getCashFlowTotals(int $fiscalYearId, ?int $branchId = null, ?array $rows = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $rows ??= $this->getCashFlow($fiscalYearId, $branchId, $companyId, $bookCode);

        $inflow = array_sum(array_column($rows, 'inflow'));
        $outflow = array_sum(array_column($rows, 'outflow'));
        $activities = $this->getCashFlowActivityTotals($fiscalYearId, $branchId, $companyId, $bookCode);

        return [
            'cash_inflow' => round($inflow, 2),
            'cash_outflow' => round($outflow, 2),
            // Independen dari klasifikasi: perubahan kas langsung dari baris akun kas.
            'net_change' => $this->getCashNetChange($fiscalYearId, $branchId, $companyId, $bookCode),
            'operating_cash_flow' => $activities['operating'],
            'investing_cash_flow' => $activities['investing'],
            'financing_cash_flow' => $activities['financing'],
        ];
    }

    /**
     * Perubahan kas periode: jumlah (debit - kredit) seluruh baris akun kas pada
     * jurnal posted tahun fiskal. Himpunan jurnal sama dengan klasifikasi aktivitas.
     */
    public function getCashNetChange(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): float
    {
        $cashAccountIds = $this->cashAccountIds();

        if ($cashAccountIds === []) {
            return 0.0;
        }

        // Derived table id jurnal terfilter memakai indeks (fy, status)/(company, book, fy, status)
        // sehingga MariaDB tidak full-scan journal_entries akibat predikat OR opening balance.
        $entriesSub = $this->postedFiscalYearEntryIdsQuery($fiscalYearId, $companyId, $bookCode, true);

        $balance = DB::table('journal_entry_lines')
            ->joinSub($entriesSub, 'filtered_entries', 'filtered_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as balance')
            ->value('balance');

        return round((float) $balance, 2);
    }

    /**
     * Saldo kas awal periode: jumlah mutasi kas posted sebelum tanggal mulai
     * tahun fiskal, ditambah kas cutover yang bertanggal di dalam tahun fiskal
     * berjalan (jurnal opening/CUTOVER-OB-*). Tanpa kolom saldo awal baru,
     * sehingga tidak perlu migrasi.
     */
    public function getOpeningCashBalance(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): float
    {
        $fiscalYear = FiscalYear::findOrFail($fiscalYearId);
        $cashAccountIds = $this->cashAccountIds();

        if ($cashAccountIds === []) {
            return 0.0;
        }

        // Lintas versi COA: jurnal tahun lalu memakai akun versi lama, jadi akun
        // kas dikenali dari flag is_cash_flow di versi mana pun, bukan versi terpilih.
        $entriesSub = DB::table('journal_entries')
            ->where('journal_entries.status', 'posted')
            ->where(function ($query) use ($fiscalYear, $fiscalYearId): void {
                $query->where(function ($prior) use ($fiscalYear): void {
                    // Jurnal pembuka tahun sebelumnya merangkum riwayat yang sudah dijumlahkan di sini.
                    $prior->where('journal_entries.entry_date', '<', $fiscalYear->start_date->toDateString())
                        ->where(function ($rollover): void {
                            $rollover->whereNull('journal_entries.reference')
                                ->orWhere('journal_entries.reference', 'not like', 'OPENING-FY-%');
                        });
                })
                    ->orWhere(function ($currentYear) use ($fiscalYearId): void {
                        // Kas cutover yang terjadi pada/atau setelah tanggal mulai FY berjalan
                        // adalah saldo awal, bukan arus kas periode. OPENING-FY-% tidak ikut di
                        // sini karena saldo tahun lalu sudah ditangkap oleh entry_date < start.
                        $currentYear->where('journal_entries.fiscal_year_id', $fiscalYearId)
                            ->where(function ($opening): void {
                                $opening->where('journal_entries.journal_type', 'opening')
                                    ->orWhere('journal_entries.reference', 'like', 'CUTOVER-OB-%');
                            })
                            ->where(function ($rollover): void {
                                $rollover->whereNull('journal_entries.reference')
                                    ->orWhere('journal_entries.reference', 'not like', 'OPENING-FY-%');
                            });
                    });
            })
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
            ->tap(fn ($q) => BookQueryScope::apply($q, 'journal_entries.book_code', $companyId, $bookCode))
            ->select('journal_entries.id');

        $balance = DB::table('journal_entry_lines')
            ->joinSub($entriesSub, 'opening_entries', 'opening_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as balance')
            ->value('balance');

        return round((float) $balance, 2);
    }

    /**
     * Klasifikasi arus kas per aktivitas (operasi, investasi, pendanaan).
     *
     * Setiap jurnal posted yang menyentuh akun kas dipecah per baris lawan:
     * kontribusi baris lawan = kredit - debit (kas masuk bernilai positif).
     * Karena jurnal seimbang, jumlah kontribusi sama dengan perubahan kas.
     * Baris lawan yang juga akun kas (transfer antar kas) saling meniadakan.
     *
     * Kelompok ditentukan dari akun lawan:
     * - investasi: akun laba/rugi pelepasan aset (pengaturan), atau sub_type
     *   non_current_asset (aset tetap & akumulasi penyusutan)
     * - pendanaan: sub_type non_current_liability atau type equity
     * - operasi: selain itu
     *
     * @return array{operating: float, investing: float, financing: float}
     */
    public function getCashFlowActivityTotals(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $disposalAccountIds = $this->assetDisposalAccountIds();
        $accounts = DB::table('accounts')->get(['id', 'type', 'sub_type', 'is_cash_flow']);

        $cashIds = [];
        $nonCashIds = [];
        $investingIds = [];
        $financingIds = [];
        $operatingIds = [];

        foreach ($accounts as $account) {
            $accountId = (int) $account->id;
            if ((bool) $account->is_cash_flow) {
                $cashIds[] = $accountId;

                continue;
            }

            $nonCashIds[] = $accountId;
            $type = $account->type !== null ? (string) $account->type : null;
            $subType = $account->sub_type !== null ? (string) $account->sub_type : null;
            $activity = in_array($accountId, $disposalAccountIds, true)
                ? 'investing'
                : $this->classifyCashFlowActivity($type, $subType);

            if ($activity === 'investing') {
                $investingIds[] = $accountId;
            } elseif ($activity === 'financing') {
                $financingIds[] = $accountId;
            } else {
                $operatingIds[] = $accountId;
            }
        }

        if ($cashIds === [] || $nonCashIds === []) {
            return ['operating' => 0.0, 'investing' => 0.0, 'financing' => 0.0];
        }

        // Himpunan jurnal sama dengan net_change (tanpa filter versi COA pada baris
        // lawan), agar jumlah aktivitas selalu sama dengan perubahan kas. Hanya jurnal
        // yang punya baris kas (pada filter cabang yang sama bila ada) yang dihitung;
        // kontribusi baris lawan non-kas (credit - debit) dijumlahkan di SQL.
        $cashEntryIdsSub = DB::table('journal_entry_lines')
            ->joinSub(
                $this->postedFiscalYearEntryIdsQuery($fiscalYearId, $companyId, $bookCode, true),
                'je_cash',
                'je_cash.id',
                '=',
                'journal_entry_lines.journal_entry_id',
            )
            ->whereIn('journal_entry_lines.account_id', $cashIds)
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->groupBy('journal_entry_lines.journal_entry_id')
            ->select('journal_entry_lines.journal_entry_id');

        $row = DB::table('journal_entry_lines')
            ->joinSub($cashEntryIdsSub, 'cash_entries', 'cash_entries.journal_entry_id', '=', 'journal_entry_lines.journal_entry_id')
            ->whereIn('journal_entry_lines.account_id', $nonCashIds)
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->selectRaw($this->cashFlowContributionSumSql($operatingIds) . ' as operating_sum')
            ->selectRaw($this->cashFlowContributionSumSql($investingIds) . ' as investing_sum')
            ->selectRaw($this->cashFlowContributionSumSql($financingIds) . ' as financing_sum')
            ->first();

        return [
            'operating' => round((float) ($row->operating_sum ?? 0), 2),
            'investing' => round((float) ($row->investing_sum ?? 0), 2),
            'financing' => round((float) ($row->financing_sum ?? 0), 2),
        ];
    }

    /**
     * Get monthly revenue vs expense trends for a fiscal year.
     *
     * @return array<int, array{month: int, label: string, revenue: float, expenses: float, net_income: float}>
     */
    public function getMonthlyTrends(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $fiscalYear = FiscalYear::findOrFail($fiscalYearId);
        $coaVersion = $this->resolveCoaVersionForFiscalYear($fiscalYear);

        if (! $coaVersion) {
            return [];
        }

        // Agregasi per bulan di SQL: hanya 12 baris agregat yang dikembalikan, bukan
        // ratusan ribu model baris jurnal yang di-bucket di PHP. Klasifikasi jenis akun
        // lewat daftar ID hasil query kecil di atas menghindari lookup baris `accounts`
        // untuk setiap baris jurnal, sementara SUM tetap dihitung SQL DECIMAL per bulan.
        $plIds = $this->profitLossAccountIds((int) $coaVersion->id);
        $revenueIds = $plIds['revenue'];
        $expenseIds = $plIds['expense'];
        $allPlIds = $plIds['all'];
        $revPh = implode(',', array_fill(0, max(1, count($revenueIds)), '?'));
        $expPh = implode(',', array_fill(0, max(1, count($expenseIds)), '?'));

        $rows = DB::table('journal_entry_lines')
            ->join('journal_entries as je', 'je.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('je.fiscal_year_id', $fiscalYearId)
            ->where('je.status', 'posted')
            ->where('je.journal_type', '<>', self::CLOSING_JOURNAL_TYPE)
            ->tap(fn ($query) => CompanyQueryScope::applyColumn($query, 'je.company_id', $companyId))
            ->tap(fn ($query) => BookQueryScope::apply($query, 'je.book_code', $companyId, $bookCode))
            ->whereIn('journal_entry_lines.account_id', $allPlIds !== [] ? $allPlIds : [0])
            ->when($branchId !== null, fn ($query) => $query->where('journal_entry_lines.branch_id', $branchId))
            ->groupByRaw('MONTH(je.entry_date)')
            ->selectRaw('MONTH(je.entry_date) as month_num')
            ->selectRaw("COALESCE(SUM(CASE WHEN journal_entry_lines.account_id IN ({$revPh}) THEN journal_entry_lines.credit - journal_entry_lines.debit ELSE 0 END), 0) as revenue_sum", $revenueIds !== [] ? $revenueIds : [0])
            ->selectRaw("COALESCE(SUM(CASE WHEN journal_entry_lines.account_id IN ({$expPh}) THEN journal_entry_lines.debit - journal_entry_lines.credit ELSE 0 END), 0) as expenses_sum", $expenseIds !== [] ? $expenseIds : [0])
            ->get();

        $dataByMonth = [];
        foreach ($rows as $row) {
            $month = (int) $row->month_num;
            $dataByMonth[$month] = [
                'revenue' => (float) $row->revenue_sum,
                'expenses' => (float) $row->expenses_sum,
            ];
        }

        $months = [];
        $startMonth = (int) $fiscalYear->start_date->format('n');

        for ($i = 0; $i < 12; $i++) {
            $monthNum = (($startMonth - 1 + $i) % 12) + 1;
            $revenue = $dataByMonth[$monthNum]['revenue'] ?? 0.0;
            $expenses = $dataByMonth[$monthNum]['expenses'] ?? 0.0;

            $months[] = [
                'month' => $monthNum,
                'label' => date('M', mktime(0, 0, 0, $monthNum, 1)),
                'revenue' => $revenue,
                'expenses' => $expenses,
                'net_income' => $revenue - $expenses,
            ];
        }

        return $months;
    }

    /**
     * Get Balance Sheet Report
     */
    public function getBalanceSheet(
        int $fiscalYearId,
        ?int $comparisonFiscalYearId = null,
        ?int $branchId = null,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
    ): array {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return $this->emptyBalanceSheetReport();
        }

        // 1. Get Asset, Liability, Equity Accounts
        // We need to fetch balances for BOTH years.
        // Complex part: COA might be different.
        // For this task, we assume we display the CURRENT COA structure,
        // and map previous years data to it IF possible (via mapping or just same code).
        // Design doc says: "Sistem akan mencoba mencocokkan akun berdasarkan kolom code."

        /** @var Collection<int, Account> $allAccounts */
        $allAccounts = $this->withOpeningBalances(
            $this->loadAccountsWithPostedSums($coaVersion->id, $fiscalYearId, $branchId, companyId: $companyId, bookCode: $bookCode),
            $coaVersion,
            $branchId,
            $companyId,
            $bookCode,
        );

        // Current-year earnings are derived from the same aggregate query, so
        // revenue/expense balances are not fetched a second time.
        $netIncome = $this->calculateNetIncomeFromAccounts($allAccounts);

        /** @var Collection<int, Account> $accounts */
        $accounts = $allAccounts
            ->whereIn('type', ['asset', 'liability', 'equity'])
            ->values();

        [
            'comparisonBalanceByCurrentAccountId' => $comparisonBalanceByCurrentAccountId,
            'comparisonNetIncome' => $comparisonNetIncome,
        ] = $this->prepareComparisonContext($accounts, $comparisonFiscalYearId, $branchId, [], $companyId, $bookCode, withOpening: true);

        $clearingReclass = $this->extractClearingReclassification(
            $accounts,
            $branchId,
            $comparisonFiscalYearId,
            $comparisonBalanceByCurrentAccountId,
        );
        $accounts = $clearingReclass['accounts'];

        ['buckets' => $buckets, 'totals' => $totals] = $this->collectAccountBuckets(
            $accounts,
            $comparisonFiscalYearId,
            $comparisonBalanceByCurrentAccountId,
            [
                'asset' => ['bucket' => 'assets', 'total' => 'assets'],
                'liability' => ['bucket' => 'liabilities', 'total' => 'liabilities'],
                'equity' => ['bucket' => 'equity', 'total' => 'equity'],
            ]
        );

        if ($clearingReclass['item'] !== null) {
            $bucket = $clearingReclass['bucket'];
            $buckets[$bucket][] = $clearingReclass['item'];
            $totals[$bucket] += $clearingReclass['item']['balance'];
            $totals["comparison_{$bucket}"] += $clearingReclass['item']['comparison_balance'];
        }

        // Add Current Year Earnings to Equity
        $this->appendCurrentYearEarnings($buckets, $totals, $netIncome, $comparisonNetIncome);

        $this->appendChangeMetrics($totals, ['assets', 'liabilities', 'equity']);

        return [
            'assets' => $this->buildTree($buckets['assets']),
            'liabilities' => $this->buildTree($buckets['liabilities']),
            'equity' => $this->buildTree($buckets['equity']),
            'totals' => $totals,
        ];
    }

    /**
     * @param  bool  $withoutDepartment  Hanya baris jurnal tanpa departemen (department_id IS NULL).
     *                                   Tidak bisa dikombinasikan dengan $departmentId.
     */
    public function getIncomeStatement(
        int $fiscalYearId,
        ?int $comparisonFiscalYearId = null,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
    ): array {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return $this->emptyIncomeStatementReport();
        }

        $departmentFilter = ['departmentId' => $departmentId, 'withoutDepartment' => $withoutDepartment];

        // Dalam batch dashboard tanpa filter cabang, neraca sudah memuat seluruh akun COA
        // (termasuk revenue/expense); gunakan ulang koleksi itu di memori tanpa query agregat kedua.
        // Di luar kondisi itu jalur SQL lama dipertahankan persis.
        // Tahun yang sudah ditutup dikecualikan: neraca menghitung jurnal penutup, laba rugi tidak.
        if ($this->postedSumsMemoDepth > 0 && $branchId === null && $departmentId === null && ! $withoutDepartment
            && ! $this->hasClosingEntries($fiscalYearId)) {
            $loadedAll = $this->loadAccountsWithPostedSums(
                $coaVersion->id,
                $fiscalYearId,
                null,
                null,
                false,
                false,
                $companyId,
                $bookCode,
            );

            /** @var Collection<int, Account> $accounts */
            $accounts = $loadedAll->whereIn('type', ['revenue', 'expense'])->values();
        } else {
            $accounts = $this->profitLossAccountsWithPostedSums(
                $coaVersion->id,
                $fiscalYearId,
                $branchId,
                $departmentId,
                $withoutDepartment,
                $companyId,
                $bookCode,
            );
        }

        ['comparisonBalanceByCurrentAccountId' => $comparisonBalanceByCurrentAccountId]
            = $this->prepareComparisonContext($accounts, $comparisonFiscalYearId, $branchId, $departmentFilter, $companyId, $bookCode, excludeClosing: true);

        ['buckets' => $buckets, 'totals' => $totals] = $this->collectAccountBuckets(
            $accounts,
            $comparisonFiscalYearId,
            $comparisonBalanceByCurrentAccountId,
            [
                'revenue' => ['bucket' => 'revenues', 'total' => 'revenue'],
                'expense' => ['bucket' => 'expenses', 'total' => 'expense'],
            ]
        );

        $totals['net_income'] = $totals['revenue'] - $totals['expense'];
        $totals['comparison_net_income'] = $totals['comparison_revenue'] - $totals['comparison_expense'];

        $this->appendChangeMetrics($totals, ['revenue', 'expense', 'net_income']);

        return [
            'revenues' => $this->buildTree($buckets['revenues']),
            'expenses' => $this->buildTree($buckets['expenses']),
            'totals' => $totals,
        ];
    }

    /**
     * Akun pendapatan dan beban versi COA tahun fiskal itu beserta mutasi posted-nya, dengan filter yang sama seperti
     * {@see getIncomeStatement()}. Kosong bila tahun fiskal belum punya versi COA.
     *
     * @return Collection<int, Account>
     */
    public function getProfitLossAccounts(
        int $fiscalYearId,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        ?int $companyId = null,
    ): Collection {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        return $coaVersion
            ? $this->profitLossAccountsWithPostedSums($coaVersion->id, $fiscalYearId, $branchId, $departmentId, $withoutDepartment, $companyId)
            : new Collection;
    }

    /**
     * Laba Rugi per departemen (pivot): satu kolom per departemen yang punya mutasi,
     * ditambah kolom "tanpa departemen" (department_id NULL) dan total.
     *
     * Saldo per (akun, departemen) memakai aturan saldo yang sama dengan getIncomeStatement,
     * sehingga total per akun dan total laba bersih sama dengan Laba Rugi biasa untuk
     * tahun fiskal & cabang yang sama. Tidak ada roll-up parent (cermin collectAccountBuckets).
     *
     * @return array{
     *     departments: list<array{key: string, id: ?int, name: ?string}>,
     *     revenues: list<array<string, mixed>>,
     *     expenses: list<array<string, mixed>>,
     *     totals: array<string, array{by_department: array<string, float>, total: float}>,
     * }
     */
    public function getProfitLossByDepartment(int $fiscalYearId, ?int $branchId = null, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return $this->emptyProfitLossByDepartmentReport();
        }

        /** @var Collection<int, Account> $accounts */
        $accounts = Account::query()
            ->where('accounts.coa_version_id', $coaVersion->id)
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->orderBy('accounts.code')
            ->get();

        $netsByAccountAndDepartment = $this->netsByAccountAndDepartment($coaVersion->id, $fiscalYearId, $branchId, $companyId, $bookCode);

        $departmentRows = $this->departmentsWithMovement($coaVersion->id, $fiscalYearId, $branchId, $companyId, $bookCode);

        $departments = $departmentRows->map(fn (stdClass $row): array => [
            'key' => (string) $row->department_key,
            'id' => $row->department_id !== null ? (int) $row->department_id : null,
            'name' => $row->department_name,
        ])->values()->all();

        $columnKeys = array_map(fn (array $department): string => $department['key'], $departments);

        $revenues = [];
        $expenses = [];
        $totals = [
            'revenue' => ['by_department' => [], 'total' => 0.0],
            'expense' => ['by_department' => [], 'total' => 0.0],
            'net_income' => ['by_department' => [], 'total' => 0.0],
        ];

        foreach ($columnKeys as $key) {
            $totals['revenue']['by_department'][$key] = 0.0;
            $totals['expense']['by_department'][$key] = 0.0;
        }

        foreach ($accounts as $account) {
            $normalBalance = $this->effectiveNormalBalance($account);
            $byDepartment = [];
            $accountTotal = 0.0;

            foreach ($columnKeys as $key) {
                $net = $netsByAccountAndDepartment[$account->id][$key] ?? ['debit' => 0.0, 'credit' => 0.0];
                $balance = $this->computeAccountBalance($normalBalance, $net['debit'], $net['credit']);
                $byDepartment[$key] = $balance;
                $accountTotal += $balance;
                $totals[$account->type]['by_department'][$key] += $balance;
            }

            $totals[$account->type]['total'] += $accountTotal;

            $row = [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
                'normal_balance' => $account->normal_balance,
                'level' => $account->level,
                'parent_id' => $account->parent_id,
                'by_department' => $byDepartment,
                'total' => $accountTotal,
            ];

            if ($account->type === 'revenue') {
                $revenues[] = $row;
            } else {
                $expenses[] = $row;
            }
        }

        foreach ($columnKeys as $key) {
            $totals['net_income']['by_department'][$key] =
                $totals['revenue']['by_department'][$key] - $totals['expense']['by_department'][$key];
        }
        $totals['net_income']['total'] = $totals['revenue']['total'] - $totals['expense']['total'];

        return [
            'departments' => $departments,
            'revenues' => $revenues,
            'expenses' => $expenses,
            'totals' => $totals,
        ];
    }

    public function getComparativeReport(
        int $fiscalYearId,
        ?int $comparisonFiscalYearId = null,
        ?int $branchId = null,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
    ): array {
        $coaVersion = $this->resolveRequiredCoaVersion($fiscalYearId);

        if (! $coaVersion) {
            return [
                'assets' => [],
                'liabilities' => [],
                'equity' => [],
                'revenues' => [],
                'expenses' => [],
                'totals' => [],
            ];
        }

        /** @var Collection<int, Account> $accounts */
        $accounts = $this->accountsWithPostedSums($coaVersion->id, $fiscalYearId, $branchId, companyId: $companyId, bookCode: $bookCode)
            ->orderBy('code')
            ->get();
        $accounts = $this->withOpeningBalances($accounts, $coaVersion, $branchId, $companyId, $bookCode);

        ['comparisonBalanceByCurrentAccountId' => $comparisonBalanceByCurrentAccountId]
            = $this->prepareComparisonContext($accounts, $comparisonFiscalYearId, $branchId, [], $companyId, $bookCode, withOpening: true);

        ['buckets' => $buckets, 'totals' => $totals] = $this->collectAccountBuckets(
            $accounts,
            $comparisonFiscalYearId,
            $comparisonBalanceByCurrentAccountId,
            [
                'asset' => ['bucket' => 'assets', 'total' => 'assets'],
                'liability' => ['bucket' => 'liabilities', 'total' => 'liabilities'],
                'equity' => ['bucket' => 'equity', 'total' => 'equity'],
                'revenue' => ['bucket' => 'revenues', 'total' => 'revenues'],
                'expense' => ['bucket' => 'expenses', 'total' => 'expenses'],
            ]
        );

        // Laba tahun berjalan (pendapatan - beban) masuk ekuitas pada kedua
        // periode agar Kewajiban + Ekuitas = Aset di laporan perbandingan.
        $netIncome = $totals['revenues'] - $totals['expenses'];
        $comparisonNetIncome = $totals['comparison_revenues'] - $totals['comparison_expenses'];
        $this->appendCurrentYearEarnings($buckets, $totals, $netIncome, $comparisonNetIncome);

        $this->appendChangeMetrics($totals, ['assets', 'liabilities', 'equity', 'revenues', 'expenses']);

        return [
            'assets' => $this->buildTree($buckets['assets']),
            'liabilities' => $this->buildTree($buckets['liabilities']),
            'equity' => $this->buildTree($buckets['equity']),
            'revenues' => $this->buildTree($buckets['revenues']),
            'expenses' => $this->buildTree($buckets['expenses']),
            'totals' => $totals,
        ];
    }

    /**
     * @param  array<string, float|int>  $totals
     * @param  array<int, string>  $keys
     */
    public function appendChangeMetrics(array &$totals, array $keys): void
    {
        foreach ($keys as $key) {
            $comparisonKey = "comparison_{$key}";
            $comparisonValue = (float) ($totals[$comparisonKey] ?? 0);
            $changeValue = (float) ($totals[$key] ?? 0) - $comparisonValue;

            $totals["change_{$key}"] = $changeValue;
            $totals["change_percentage_{$key}"] = $comparisonValue != 0
                ? ($changeValue / abs($comparisonValue)) * 100
                : 0;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $elements
     * @return array<int, array<string, mixed>>
     */
    public function buildTree(array $elements, $parentId = null): array
    {
        $branch = [];

        foreach ($elements as $element) {
            if ($element['parent_id'] == $parentId) {
                // We MUST pass $elements (the full flat list) to find children.
                $children = $this->buildTree($elements, $element['id']);

                // Initialize default if not set (for safety, though we set it in main loop)
                $element['balance'] = $element['balance'] ?? 0;
                $element['comparison_balance'] = $element['comparison_balance'] ?? 0;

                if ($children) {
                    $element['children'] = $children;

                    // Aggregate balances from children
                    $element['balance'] += collect($children)->sum('balance');
                    $element['comparison_balance'] += collect($children)->sum('comparison_balance');
                }

                // Calculate Variance (Change & Change %)
                // Change = Current - Comparison
                $element['change'] = $element['balance'] - $element['comparison_balance'];

                // Change % = (Change / Comparison) * 100
                if ($element['comparison_balance'] != 0) {
                    $element['change_percentage'] = ($element['change'] / abs($element['comparison_balance'])) * 100;
                } else {
                    $element['change_percentage'] = 0; // Or null to indicate N/A? Let's use 0 or handle in UI
                }

                $branch[] = $element;
            }
        }

        return $branch;
    }

    private function emptyBalanceSheetReport(): array
    {
        return [
            'assets' => [],
            'liabilities' => [],
            'equity' => [],
            'totals' => [
                'assets' => 0,
                'liabilities' => 0,
                'equity' => 0,
                'current_year_earnings' => 0,
                'comparison_assets' => 0,
                'comparison_liabilities' => 0,
                'comparison_equity' => 0,
                'change_assets' => 0,
                'change_liabilities' => 0,
                'change_equity' => 0,
                'change_percentage_assets' => 0,
                'change_percentage_liabilities' => 0,
                'change_percentage_equity' => 0,
            ],
        ];
    }

    private function emptyProfitLossByDepartmentReport(): array
    {
        return [
            'departments' => [],
            'revenues' => [],
            'expenses' => [],
            'totals' => [
                'revenue' => ['by_department' => [], 'total' => 0.0],
                'expense' => ['by_department' => [], 'total' => 0.0],
                'net_income' => ['by_department' => [], 'total' => 0.0],
            ],
        ];
    }

    /**
     * Mutasi posted pendapatan/beban per (akun, departemen). Kunci departemen 'none' untuk
     * baris tanpa departemen. Scope identik dengan accountsWithPostedSums (tanpa filter
     * saldo awal) agar sejajar dengan getIncomeStatement.
     *
     * @return array<int, array<string, array{debit: float, credit: float}>>
     */
    private function netsByAccountAndDepartment(int $coaVersionId, int $fiscalYearId, ?int $branchId, ?int $companyId = null, string $bookCode = 'STATUTORY'): array
    {
        $rows = $this->profitLossLineQuery($coaVersionId, $fiscalYearId, $branchId, $companyId, $bookCode)
            ->groupBy('journal_entry_lines.account_id', 'journal_entry_lines.department_id')
            ->select('journal_entry_lines.account_id', 'journal_entry_lines.department_id')
            ->selectRaw('SUM(journal_entry_lines.debit) as debit_sum')
            ->selectRaw('SUM(journal_entry_lines.credit) as credit_sum')
            ->get();

        $nets = [];

        foreach ($rows as $row) {
            $key = $row->department_id === null ? FinancialReportDepartmentFilter::NONE : (string) $row->department_id;
            $nets[(int) $row->account_id][$key] = [
                'debit' => (float) $row->debit_sum,
                'credit' => (float) $row->credit_sum,
            ];
        }

        return $nets;
    }

    /**
     * Departemen yang punya mutasi pada akun pendapatan/beban, plus 'none' bila ada baris
     * tanpa departemen. Departemen tanpa transaksi tidak ikut.
     *
     * @return Collection<int, stdClass>
     */
    private function departmentsWithMovement(int $coaVersionId, int $fiscalYearId, ?int $branchId, ?int $companyId = null, string $bookCode = 'STATUTORY'): Collection
    {
        $rows = $this->profitLossLineQuery($coaVersionId, $fiscalYearId, $branchId, $companyId, $bookCode)
            ->leftJoin('departments', 'departments.id', '=', 'journal_entry_lines.department_id')
            ->groupBy('journal_entry_lines.department_id', 'departments.name')
            ->select('journal_entry_lines.department_id', 'departments.name as department_name')
            ->orderByRaw('journal_entry_lines.department_id IS NULL')
            ->orderBy('departments.name')
            ->orderBy('journal_entry_lines.department_id')
            ->get();

        return $rows->map(function (stdClass $row): stdClass {
            $isWithoutDepartment = $row->department_id === null;

            $row->department_key = $isWithoutDepartment ? FinancialReportDepartmentFilter::NONE : (string) $row->department_id;
            $row->department_name = $isWithoutDepartment ? null : (string) $row->department_name;
            $row->department_id = $isWithoutDepartment ? null : (int) $row->department_id;

            return $row;
        });
    }

    /**
     * Basis baris jurnal Laba Rugi: posted, tahun fiskal, cabang opsional, akun pendapatan/beban
     * dari versi CoA tahun tersebut.
     */
    private function profitLossLineQuery(int $coaVersionId, int $fiscalYearId, ?int $branchId, ?int $companyId = null, string $bookCode = 'STATUTORY'): QueryBuilder
    {
        return DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.journal_type', '<>', self::CLOSING_JOURNAL_TYPE)
            ->where('accounts.coa_version_id', $coaVersionId)
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
            ->tap(fn ($q) => BookQueryScope::apply($q, 'journal_entries.book_code', $companyId, $bookCode));
    }

    private function emptyIncomeStatementReport(): array
    {
        return [
            'revenues' => [],
            'expenses' => [],
            'totals' => [
                'revenue' => 0,
                'expense' => 0,
                'net_income' => 0,
                'comparison_revenue' => 0,
                'comparison_expense' => 0,
                'comparison_net_income' => 0,
                'change_revenue' => 0,
                'change_expense' => 0,
                'change_net_income' => 0,
                'change_percentage_revenue' => 0,
                'change_percentage_expense' => 0,
                'change_percentage_net_income' => 0,
            ],
        ];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     */
    private function calculateNetIncomeFromAccounts(Collection $accounts): float
    {
        $revenue = 0;
        $expense = 0;

        foreach ($accounts as $account) {
            if ($account->type === 'revenue') {
                // Revenue is Credit normal
                $revenue += ((float) ($account->posted_credit_sum ?? 0)) - ((float) ($account->posted_debit_sum ?? 0));
            } elseif ($account->type === 'expense') {
                // Expense is Debit normal
                $expense += ((float) ($account->posted_debit_sum ?? 0)) - ((float) ($account->posted_credit_sum ?? 0));
            }
        }

        return $revenue - $expense;
    }

    private function resolveRequiredCoaVersion(int $fiscalYearId): ?CoaVersion
    {
        $fiscalYear = FiscalYear::findOrFail($fiscalYearId);

        return $this->resolveCoaVersionForFiscalYear($fiscalYear);
    }

    private function resolveCoaVersionForFiscalYear(FiscalYear $fiscalYear): ?CoaVersion
    {
        /** @var CoaVersion|null $coaVersion */
        $coaVersion = $fiscalYear->coaVersions()
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'archived' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END")
            ->orderByDesc('id')
            ->first();

        // Tahun fiskalnya sudah dimuat: hindari query ulang saat menghitung saldo awal.
        return $coaVersion?->setRelation('fiscalYear', $fiscalYear);
    }

    private function resolveComparisonCoaVersion(?int $comparisonFiscalYearId): ?CoaVersion
    {
        if (! $comparisonFiscalYearId) {
            return null;
        }

        /** @var FiscalYear|null $comparisonFiscalYear */
        $comparisonFiscalYear = FiscalYear::find($comparisonFiscalYearId);

        return $comparisonFiscalYear
            ? $this->resolveCoaVersionForFiscalYear($comparisonFiscalYear)
            : null;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array{
     *     comparisonCoaVersion: ?CoaVersion,
     *     comparisonBalanceByCurrentAccountId: array<int, float|int>,
     *     comparisonNetIncome: float
     * }
     */
    private function prepareComparisonContext(
        Collection $accounts,
        ?int $comparisonFiscalYearId,
        ?int $branchId = null,
        array $departmentFilter = [],
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
        bool $withOpening = false,
        bool $excludeClosing = false,
    ): array {
        $comparisonCoaVersion = $this->resolveComparisonCoaVersion($comparisonFiscalYearId);

        if (! $comparisonFiscalYearId || ! $comparisonCoaVersion) {
            return [
                'comparisonCoaVersion' => null,
                'comparisonBalanceByCurrentAccountId' => [],
                'comparisonNetIncome' => 0.0,
            ];
        }

        // Fetch the comparison CoA once: the same rows feed the comparison
        // balance map, mapping sources, and comparison net income.
        /** @var Collection<int, Account> $comparisonAccounts */
        $comparisonAccounts = $this->loadAccountsWithPostedSums(
            $comparisonCoaVersion->id,
            $comparisonFiscalYearId,
            $branchId,
            $departmentFilter['departmentId'] ?? null,
            $departmentFilter['withoutDepartment'] ?? false,
            false,
            $companyId,
            $bookCode,
            $excludeClosing && $this->hasClosingEntries($comparisonFiscalYearId),
        );

        if ($withOpening) {
            $comparisonAccounts = $this->withOpeningBalances(
                $comparisonAccounts,
                $comparisonCoaVersion,
                $branchId,
                $companyId,
                $bookCode,
            );
        }

        return [
            'comparisonCoaVersion' => $comparisonCoaVersion,
            'comparisonBalanceByCurrentAccountId' => $this->buildComparisonBalanceMap($accounts, $comparisonAccounts),
            'comparisonNetIncome' => $this->calculateNetIncomeFromAccounts($comparisonAccounts),
        ];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  array<int, float>  $comparisonBalanceByCurrentAccountId
     * @return array{accounts: Collection<int, Account>, item: array<string, mixed>|null, bucket: string}
     */
    private function extractClearingReclassification(
        Collection $accounts,
        ?int $branchId,
        ?int $comparisonFiscalYearId,
        array $comparisonBalanceByCurrentAccountId,
    ): array {
        if ($branchId === null) {
            return ['accounts' => $accounts, 'item' => null, 'bucket' => 'assets'];
        }

        /** @var Account|null $clearing */
        $clearing = $accounts->firstWhere('code', InterBranchClearingService::CLEARING_CODE);

        if (! $clearing) {
            return ['accounts' => $accounts, 'item' => null, 'bucket' => 'assets'];
        }

        $remaining = $accounts->reject(
            fn (Account $account): bool => $account->code === InterBranchClearingService::CLEARING_CODE,
        )->values();

        $balance = $this->computeAccountBalance(
            $clearing->normal_balance,
            $clearing->posted_debit_sum ?? 0,
            $clearing->posted_credit_sum ?? 0,
        );
        $comparisonBalance = $comparisonFiscalYearId
            ? (float) ($comparisonBalanceByCurrentAccountId[$clearing->id] ?? 0)
            : 0.0;

        if (round($balance, 2) === 0.0 && round($comparisonBalance, 2) === 0.0) {
            return ['accounts' => $remaining, 'item' => null, 'bucket' => 'assets'];
        }

        $isDueFrom = $balance >= 0;

        $item = [
            'id' => $clearing->id,
            'code' => $clearing->code,
            'name' => $isDueFrom ? 'Due From Branches' : 'Due To Branches',
            'level' => 1,
            'parent_id' => null,
            'balance' => $isDueFrom ? $balance : -$balance,
            'comparison_balance' => $isDueFrom ? $comparisonBalance : -$comparisonBalance,
            'sub_type' => $isDueFrom ? 'current_asset' : 'current_liability',
        ];

        return [
            'accounts' => $remaining,
            'item' => $item,
            'bucket' => $isDueFrom ? 'assets' : 'liabilities',
        ];
    }

    private function buildReportItem(Account $account, float $balance, float $comparisonBalance): array
    {
        return [
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'level' => $account->level,
            'parent_id' => $account->parent_id,
            'balance' => $balance,
            'comparison_balance' => $comparisonBalance,
            'sub_type' => $account->sub_type,
        ];
    }

    private function baseAccountPayload(Account $account): array
    {
        return [
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'normal_balance' => $account->normal_balance,
            'level' => $account->level,
            'parent_id' => $account->parent_id,
        ];
    }

    private function mapAccountsWithNetMovement(Collection $accounts, callable $rowBuilder): array
    {
        return $accounts->map(function (Account $account) use ($rowBuilder) {
            $debit = (float) ($account->posted_debit_sum ?? 0);
            $credit = (float) ($account->posted_credit_sum ?? 0);

            ['debit' => $netDebit, 'credit' => $netCredit] = $this->splitNetByNormalBalance(
                $account->normal_balance,
                $debit,
                $credit
            );

            return $rowBuilder($account, $debit, $credit, $netDebit, $netCredit);
        })->values()->toArray();
    }

    /**
     * @param  array<string, array{bucket: string, total: string}>  $bucketMap
     * @return array{buckets: array<string, array<int, array<string, mixed>>>, totals: array<string, float>}
     */
    private function collectAccountBuckets(
        Collection $accounts,
        ?int $comparisonFiscalYearId,
        array $comparisonBalanceByCurrentAccountId,
        array $bucketMap
    ): array {
        $buckets = [];
        $totals = [];

        foreach ($bucketMap as $config) {
            $bucketKey = $config['bucket'];
            $totalKey = $config['total'];

            $buckets[$bucketKey] = [];
            $totals[$totalKey] = 0;
            $totals["comparison_{$totalKey}"] = 0;
        }

        foreach ($accounts as $account) {
            if (! isset($bucketMap[$account->type])) {
                continue;
            }

            $debit = $account->posted_debit_sum ?? 0;
            $credit = $account->posted_credit_sum ?? 0;
            // Present balances by account type so contra accounts (e.g. an
            // accumulated-depreciation asset with a credit normal balance) net
            // against their bucket instead of inflating it (W7-05).
            $balance = $this->computeAccountBalance($this->effectiveNormalBalance($account), $debit, $credit);
            $comparisonBalance = $comparisonFiscalYearId
                ? (float) ($comparisonBalanceByCurrentAccountId[$account->id] ?? 0)
                : 0.0;

            $bucketKey = $bucketMap[$account->type]['bucket'];
            $totalKey = $bucketMap[$account->type]['total'];

            $buckets[$bucketKey][] = $this->buildReportItem($account, $balance, $comparisonBalance);
            $totals[$totalKey] += $balance;
            $totals["comparison_{$totalKey}"] += $comparisonBalance;

            // Total per akun dan per sub_type untuk kartu ringkasan
            // (computed_sections); dipakai EvaluateReportSectionsAction.
            $totals["account_{$account->code}"] = ($totals["account_{$account->code}"] ?? 0) + $balance;
            if ($account->sub_type !== null) {
                $totals[$account->sub_type] = ($totals[$account->sub_type] ?? 0) + $balance;
                $subTypeKey = "{$account->type}_{$account->sub_type}";
                $totals[$subTypeKey] = ($totals[$subTypeKey] ?? 0) + $balance;
            }
        }

        return [
            'buckets' => $buckets,
            'totals' => $totals,
        ];
    }

    private function effectiveNormalBalance(Account $account): string
    {
        return match ($account->type) {
            'asset', 'expense' => 'debit',
            'liability', 'equity', 'revenue' => 'credit',
            default => $account->normal_balance,
        };
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $buckets
     * @param  array<string, float|int>  $totals
     */
    private function appendCurrentYearEarnings(
        array &$buckets,
        array &$totals,
        float $netIncome,
        float $comparisonNetIncome,
    ): void {
        $equityRoot = $this->resolveEquityRoot($buckets['equity']);

        $buckets['equity'][] = [
            'id' => 'current_year_earnings',
            'code' => '9999-CYE',
            'name' => 'Current Year Earnings',
            'level' => $equityRoot !== null ? $equityRoot['level'] + 1 : 1,
            'parent_id' => $equityRoot['id'] ?? null,
            'balance' => $netIncome,
            'comparison_balance' => $comparisonNetIncome,
            'sub_type' => 'equity',
        ];
        $totals['equity'] += $netIncome;
        $totals['comparison_equity'] += $comparisonNetIncome;
        $totals['current_year_earnings'] = $netIncome;
        $totals['comparison_current_year_earnings'] = $comparisonNetIncome;
    }

    /**
     * Baris sintetis CYE ditampilkan sejajar 31000/32000 sebagai anak akun
     * induk ekuitas. Hanya dipakai bila COA punya tepat satu akun induk agar
     * COA datar tidak salah menempelkan CYE ke akun daun.
     *
     * @param  array<int, array<string, mixed>>  $equityItems
     * @return array{id: int|string, level: int}|null
     */
    private function resolveEquityRoot(array $equityItems): ?array
    {
        $roots = array_values(array_filter(
            $equityItems,
            static fn (array $item): bool => $item['parent_id'] === null,
        ));

        if (count($roots) !== 1) {
            return null;
        }

        return [
            'id' => $roots[0]['id'],
            'level' => (int) $roots[0]['level'],
        ];
    }

    private function computeAccountBalance(string $normalBalance, float|int $debit, float|int $credit): float
    {
        $debit = (float) $debit;
        $credit = (float) $credit;

        return $normalBalance === 'debit' ? ($debit - $credit) : ($credit - $debit);
    }

    private function applyNormalBalance(string $normalBalance, float $rawNet): float
    {
        return $normalBalance === 'debit' ? $rawNet : -$rawNet;
    }

    /**
     * Nilai mentah (debit - kredit) per akun, sebelum diterjemahkan ke sisi
     * normal akun tujuan. Dipakai agar saldo CoA arsip dapat disajikan dengan
     * tanda akun versi baru (mis. akumulasi penyusutan tetap negatif).
     *
     * @param  Collection<int, Account>  $accounts
     * @param  callable(Account): (int|string)  $keyResolver
     * @return array<int|string, float>
     */
    private function mapAccountRawNets(Collection $accounts, callable $keyResolver): array
    {
        $nets = [];

        foreach ($accounts as $account) {
            $nets[$keyResolver($account)] = (float) ($account->posted_debit_sum ?? 0)
                - (float) ($account->posted_credit_sum ?? 0);
        }

        return $nets;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<int, float>
     */
    private function mapAccountRawNetsById(Collection $accounts): array
    {
        /** @var array<int, float> $nets */
        $nets = $this->mapAccountRawNets(
            $accounts,
            static fn (Account $account): int => $account->id,
        );

        return $nets;
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return array<string, float>
     */
    private function mapAccountRawNetsByCode(Collection $accounts): array
    {
        /** @var array<string, float> $nets */
        $nets = $this->mapAccountRawNets(
            $accounts,
            static fn (Account $account): string => $account->code,
        );

        return $nets;
    }

    /**
     * @param  Collection<int, Account>  $currentAccounts
     * @param  Collection<int, Account>  $comparisonAccounts
     * @return array<int, float>
     */
    private function buildComparisonBalanceMap(
        Collection $currentAccounts,
        Collection $comparisonAccounts,
    ): array {
        $currentAccounts = $currentAccounts->values();
        $currentIds = $currentAccounts->pluck('id')->all();

        $comparisonRawNetByCode = $this->mapAccountRawNetsByCode($comparisonAccounts);
        $sourceRawNetById = $this->mapAccountRawNetsById($comparisonAccounts);

        /** @var Collection<int, Account> $currentAccountsById */
        $currentAccountsById = $currentAccounts->keyBy('id');
        $comparisonBalanceByCurrentId = array_fill_keys($currentIds, 0);
        foreach ($currentAccounts as $account) {
            $comparisonBalanceByCurrentId[$account->id] = $this->applyNormalBalance(
                $this->effectiveNormalBalance($account),
                (float) ($comparisonRawNetByCode[$account->code] ?? 0),
            );
        }

        $mappings = AccountMapping::query()
            ->whereIn('target_account_id', $currentIds)
            ->get(['source_account_id', 'target_account_id', 'type']);

        if ($mappings->isEmpty()) {
            return $comparisonBalanceByCurrentId;
        }

        $mappingRawNetSumByTargetId = [];
        foreach ($mappings as $mapping) {
            if ($mapping->type === 'split') {
                continue;
            }

            $mappingRawNetSumByTargetId[$mapping->target_account_id] =
                ($mappingRawNetSumByTargetId[$mapping->target_account_id] ?? 0)
                + ($sourceRawNetById[$mapping->source_account_id] ?? 0);
        }

        foreach ($mappingRawNetSumByTargetId as $targetId => $rawNetSum) {
            /** @var Account|null $target */
            $target = $currentAccountsById->get($targetId);
            if (! $target) {
                continue;
            }

            $comparisonBalanceByCurrentId[$targetId] = $this->applyNormalBalance(
                $this->effectiveNormalBalance($target),
                $rawNetSum,
            );
        }

        $splitGroups = $mappings->where('type', 'split')->groupBy('source_account_id');

        foreach ($splitGroups as $sourceId => $group) {
            $sourceRawNet = $sourceRawNetById[$sourceId] ?? 0;
            if (round($sourceRawNet, 2) === 0.0) {
                continue;
            }

            $targetIds = $group->pluck('target_account_id')->unique()->values()->all();
            if (count($targetIds) === 0) {
                continue;
            }

            // Pemetaan split tidak menyimpan bobot alokasi. Saldo sumber
            // ditempatkan pada target pertama (primary) agar subtotal induk
            // tetap sama dengan jumlah anak setelah pemetaan CoA lama -> baru.
            $primaryTargetId = (int) $targetIds[0];
            /** @var Account|null $target */
            $target = $currentAccountsById->get($primaryTargetId);
            if (! $target) {
                continue;
            }

            $comparisonBalanceByCurrentId[$primaryTargetId] =
                ($comparisonBalanceByCurrentId[$primaryTargetId] ?? 0)
                + $this->applyNormalBalance($this->effectiveNormalBalance($target), $sourceRawNet);
        }

        return $comparisonBalanceByCurrentId;
    }

    /**
     * Akun laba/rugi pelepasan aset (pengaturan, #442). Hasil penjualan aset masuk
     * investasi (PSAK 2), sehingga laba/rugi pelepasan tidak masuk operasi.
     *
     * @return list<int>
     */
    private function assetDisposalAccountIds(): array
    {
        $ids = [
            Setting::get(PostAssetDisposalJournalAction::GAIN_SETTING_KEY),
            Setting::get(PostAssetDisposalJournalAction::LOSS_SETTING_KEY),
        ];

        return array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            array_filter($ids, static fn (mixed $id): bool => $id !== null && $id !== ''),
        )));
    }

    private function classifyCashFlowActivity(?string $type, ?string $subType): string
    {
        if ($subType === 'non_current_asset') {
            return 'investing';
        }

        if ($subType === 'non_current_liability' || $type === 'equity') {
            return 'financing';
        }

        return 'operating';
    }

    /**
     * @return Collection<int, Account>
     */
    private function loadAccountsWithPostedSums(
        int $coaVersionId,
        int $fiscalYearId,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        bool $excludeOpeningEntries = false,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
        bool $excludeClosingEntries = false,
    ): Collection {
        $key = implode('|', [
            (string) $coaVersionId,
            (string) $fiscalYearId,
            (string) $branchId,
            (string) $departmentId,
            (string) (int) $withoutDepartment,
            (string) (int) $excludeOpeningEntries,
            (string) $companyId,
            $bookCode,
            (string) (int) $excludeClosingEntries,
        ]);

        if ($this->postedSumsMemoDepth > 0 && isset($this->postedSumsMemo[$key])) {
            return clone $this->postedSumsMemo[$key];
        }

        // Di luar memo scope dashboard SQL lama dipertahankan agar anggaran query laporan mandiri tetap sama.
        $coaAccountIds = $this->postedSumsMemoDepth > 0
            ? DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all()
            : null;

        $query = $this->accountsWithPostedSums(
            $coaVersionId,
            $fiscalYearId,
            $branchId,
            $departmentId,
            $withoutDepartment,
            $excludeOpeningEntries,
            $companyId,
            $bookCode,
            $coaAccountIds,
            $excludeClosingEntries,
        );

        /** @var Collection<int, Account> $rows */
        $rows = $query->orderBy('code')->get();

        if ($this->postedSumsMemoDepth > 0) {
            $this->postedSumsMemo[$key] = $rows;
        }

        return clone $rows;
    }

    /**
     * Gabungkan saldo awal lintas tahun ({@see OpeningBalanceReader}) ke koleksi akun tahun berjalan.
     * Koleksi asal bisa berasal dari memo dashboard, jadi akun yang berubah selalu disalin.
     *
     * @param  Collection<int, Account>  $accounts
     * @return Collection<int, Account>
     */
    private function withOpeningBalances(
        Collection $accounts,
        CoaVersion $coaVersion,
        ?int $branchId,
        ?int $companyId,
        string $bookCode,
    ): Collection {
        $opening = $this->openingBalances->read(
            $coaVersion->fiscalYear,
            $coaVersion,
            $branchId,
            $companyId,
            $bookCode,
        );

        if ($opening['rows'] === [] && $opening['prior_earnings'] === 0.0) {
            return $accounts;
        }

        $netByAccountId = [];
        $extra = [];

        foreach ($opening['rows'] as $row) {
            if ($row['mapped']) {
                $netByAccountId[$row['account_id']] = $row['net'];

                continue;
            }

            // Akun tahun lalu tanpa padanan tetap tampil, agar laporan tidak kehilangan saldo.
            $extra[] = $this->syntheticAccount($accounts, [
                'id' => $row['account_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'type' => $row['type'],
                'sub_type' => $row['sub_type'],
                'normal_balance' => $row['normal_balance'],
            ], $row['net']);
        }

        if ($opening['prior_earnings'] !== 0.0) {
            $extra[] = $this->syntheticAccount($accounts, [
                'id' => OpeningBalanceReader::PRIOR_EARNINGS_ID,
                'code' => OpeningBalanceReader::PRIOR_EARNINGS_CODE,
                'name' => __('financial_reports.prior_years_earnings'),
                'type' => 'equity',
                // Bukan 'equity': collectAccountBuckets menjumlahkan sub_type ke kunci total bernama sama.
                'sub_type' => null,
                'normal_balance' => 'credit',
            ], -$opening['prior_earnings']);
        }

        $merged = $accounts->map(fn (Account $account): Account => isset($netByAccountId[$account->id])
            ? $this->addNetToAccount(clone $account, $netByAccountId[$account->id])
            : $account);

        return $extra === []
            ? $merged
            : $merged->concat($extra)->sortBy('code', SORT_STRING)->values();
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  array<string, mixed>  $attributes
     */
    private function syntheticAccount(Collection $accounts, array $attributes, float $net): Account
    {
        // Ditempel ke akun induk bila hanya ada satu akun puncak yang memang punya anak; COA datar tetap datar.
        $roots = $accounts->filter(
            fn (Account $account): bool => $account->type === $attributes['type'] && $account->parent_id === null,
        );
        $root = $roots->count() === 1 && $accounts->contains('parent_id', $roots->first()?->id) ? $roots->first() : null;

        $account = (new Account)->forceFill([
            ...$attributes,
            'level' => $root !== null ? (int) $root->level + 1 : 1,
            'parent_id' => $root?->id,
        ]);

        return $this->addNetToAccount($account, $net);
    }

    private function addNetToAccount(Account $account, float $net): Account
    {
        $column = $net >= 0 ? 'posted_debit_sum' : 'posted_credit_sum';
        $account->setAttribute($column, round((float) ($account->getAttribute($column) ?? 0) + abs($net), 2));

        return $account;
    }

    /**
     * Daftar ID akun pendapatan dan beban satu versi COA untuk membatasi inner agregat.
     *
     * @return array{revenue: list<int>, expense: list<int>, all: list<int>}
     */
    private function profitLossAccountIds(int $coaVersionId): array
    {
        $rows = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->whereIn('type', ['revenue', 'expense'])
            ->get(['id', 'type']);

        $revenue = [];
        $expense = [];
        foreach ($rows as $row) {
            if ($row->type === 'revenue') {
                $revenue[] = (int) $row->id;
            } else {
                $expense[] = (int) $row->id;
            }
        }

        return ['revenue' => $revenue, 'expense' => $expense, 'all' => array_merge($revenue, $expense)];
    }

    /**
     * @return Collection<int, Account>
     */
    private function profitLossAccountsWithPostedSums(
        int $coaVersionId,
        int $fiscalYearId,
        ?int $branchId,
        ?int $departmentId,
        bool $withoutDepartment,
        ?int $companyId,
        string $bookCode = 'STATUTORY',
    ): Collection {
        /** @var Collection<int, Account> $accounts */
        $accounts = $this->accountsWithPostedSums(
            $coaVersionId,
            $fiscalYearId,
            $branchId,
            $departmentId,
            $withoutDepartment,
            false,
            $companyId,
            $bookCode,
            excludeClosingEntries: true,
        )
            ->whereIn('type', ['revenue', 'expense'])
            ->orderBy('code')
            ->get();

        return $accounts;
    }

    private function accountsWithPostedSums(
        int $coaVersionId,
        int $fiscalYearId,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        bool $excludeOpeningEntries = false,
        ?int $companyId = null,
        string $bookCode = 'STATUTORY',
        ?array $onlyAccountIds = null,
        bool $excludeClosingEntries = false,
    ): Builder {
        // Alias columns to posted_*_sum (NOT total_debit/total_credit): the Account
        // model defines getTotalDebitAttribute/getTotalCreditAttribute accessors that
        // recompute unfiltered sums and would shadow any query column of that name.
        $postedSums = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
            ->tap(fn ($q) => BookQueryScope::apply($q, 'journal_entries.book_code', $companyId, $bookCode))
            ->when($departmentId !== null, fn ($q) => $q->where('journal_entry_lines.department_id', $departmentId))
            ->when($withoutDepartment, fn ($q) => $q->whereNull('journal_entry_lines.department_id'))
            ->when($excludeOpeningEntries, fn ($q) => $this->excludeOpeningBalanceEntries($q))
            ->when($excludeClosingEntries, fn ($q) => $q->where('journal_entries.journal_type', '<>', self::CLOSING_JOURNAL_TYPE))
            ->when($onlyAccountIds !== null, fn ($q) => $q->whereIn('journal_entry_lines.account_id', $onlyAccountIds ?: [0]))
            ->groupBy('journal_entry_lines.account_id')
            ->select('journal_entry_lines.account_id')
            ->selectRaw('SUM(journal_entry_lines.debit) as posted_debit_sum')
            ->selectRaw('SUM(journal_entry_lines.credit) as posted_credit_sum');

        return Account::query()
            ->where('accounts.coa_version_id', $coaVersionId)
            ->leftJoinSub($postedSums, 'posted_sums', 'posted_sums.account_id', '=', 'accounts.id')
            ->select('accounts.*', 'posted_sums.posted_debit_sum', 'posted_sums.posted_credit_sum');
    }

    /**
     * Jurnal penutup tahunan beserta pembaliknya. Hanya laporan laba rugi yang mengecualikannya; neraca dan neraca saldo
     * tetap menghitungnya karena jurnal itulah yang memindahkan laba ke laba ditahan.
     */
    private function hasClosingEntries(int $fiscalYearId): bool
    {
        return DB::table('journal_entries')
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('journal_type', self::CLOSING_JOURNAL_TYPE)
            ->exists();
    }

    /**
     * Jurnal saldo awal (referensi OPENING-FY-* dan jurnal cutover opening /
     * CUTOVER-OB-*) memindahkan saldo tahun lalu / saldo cutover ke COA aktif,
     * sehingga bukan arus kas tahun berjalan. Kas awal dilaporkan terpisah
     * lewat getOpeningCashBalance() agar saldo kas tetap utuh.
     */
    private function excludeOpeningBalanceEntries(QueryBuilder|Builder $query): QueryBuilder|Builder
    {
        return $query
            ->where(function ($nested): void {
                $nested->whereNull('journal_entries.journal_type')
                    ->orWhere('journal_entries.journal_type', '<>', 'opening');
            })
            ->where(function ($nested): void {
                $nested->whereNull('journal_entries.reference')
                    ->orWhere(function ($ref): void {
                        $ref->where('journal_entries.reference', 'not like', 'OPENING-FY-%')
                            ->where('journal_entries.reference', 'not like', 'CUTOVER-OB-%');
                    });
            });
    }

    /**
     * @return array{debit: float, credit: float}
     */
    /**
     * @return list<int>
     */
    private function cashAccountIds(): array
    {
        return DB::table('accounts')
            ->where('is_cash_flow', true)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Subquery id jurnal posted satu tahun fiskal (filter cabang tetap di baris jurnal,
     * mengikuti perilaku laporan arus kas yang memfilter `journal_entry_lines.branch_id`).
     */
    private function postedFiscalYearEntryIdsQuery(
        int $fiscalYearId,
        ?int $companyId,
        string $bookCode,
        bool $excludeOpeningEntries,
    ): QueryBuilder {
        return DB::table('journal_entries')
            ->where('journal_entries.fiscal_year_id', $fiscalYearId)
            ->where('journal_entries.status', 'posted')
            ->tap(fn ($query) => CompanyQueryScope::applyColumn($query, 'journal_entries.company_id', $companyId))
            ->tap(fn ($query) => BookQueryScope::apply($query, 'journal_entries.book_code', $companyId, $bookCode))
            ->when($excludeOpeningEntries, fn ($query) => $this->excludeOpeningBalanceEntries($query))
            ->select('journal_entries.id');
    }

    /**
     * @param  list<int>  $accountIds
     */
    private function cashFlowContributionSumSql(array $accountIds): string
    {
        if ($accountIds === []) {
            return '0';
        }

        $idList = implode(',', array_map('intval', $accountIds));

        return "COALESCE(SUM(CASE WHEN journal_entry_lines.account_id IN ({$idList}) THEN journal_entry_lines.credit - journal_entry_lines.debit ELSE 0 END), 0)";
    }

    private function splitNetByNormalBalance(string $normalBalance, float|int $debit, float|int $credit): array
    {
        $balance = $this->computeAccountBalance($normalBalance, $debit, $credit);

        if ($normalBalance === 'debit') {
            return $balance >= 0
                ? ['debit' => $balance, 'credit' => 0]
                : ['debit' => 0, 'credit' => abs($balance)];
        }

        return $balance >= 0
            ? ['debit' => 0, 'credit' => $balance]
            : ['debit' => abs($balance), 'credit' => 0];
    }
}
