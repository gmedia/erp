<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Services\FinancialReportService;
use Illuminate\Support\Collection;

/**
 * Laba rugi format PSAK 118 (IFRS 18): akun dikelompokkan per kategori, tiap kategori diikuti satu subtotal berjalan.
 *
 * Nilai setiap baris adalah pengaruhnya terhadap laba (kredit - debit): pendapatan positif, beban negatif, sehingga
 * baris bisa dijumlahkan langsung ke subtotal. Saldo jurnal, pohon akun, dan rumus perubahan memakai
 * FinancialReportService agar laba bersih selalu sama dengan format standar.
 */
final class Psak118IncomeStatementBuilder
{
    /** Kategori => subtotal berjalan setelah kategori itu. */
    private const SUBTOTALS = [
        IncomeStatementCategoryResolver::OPERATING => 'operating_profit',
        IncomeStatementCategoryResolver::INVESTING => 'profit_before_financing_and_income_tax',
        IncomeStatementCategoryResolver::FINANCING => 'profit_before_income_tax',
        IncomeStatementCategoryResolver::INCOME_TAX => 'profit_from_continuing_operations',
        IncomeStatementCategoryResolver::DISCONTINUED => 'net_profit',
    ];

    private const SCALE = 2;

    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly IncomeStatementCategoryResolver $categories,
    ) {}

    public static function profitEffect(Account $account): string
    {
        return bcsub(
            (string) ($account->getAttribute('posted_credit_sum') ?? '0'),
            (string) ($account->getAttribute('posted_debit_sum') ?? '0'),
            self::SCALE,
        );
    }

    /**
     * @return array{
     *     sections: list<array{category: string, subtotal: string, accounts: array<int, array<string, mixed>>}>,
     *     totals: array<string, float|int>
     * }
     */
    public function build(
        int $fiscalYearId,
        ?int $comparisonFiscalYearId = null,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        ?int $companyId = null,
    ): array {
        return $this->buildDetailed(
            $fiscalYearId,
            $comparisonFiscalYearId,
            $branchId,
            $departmentId,
            $withoutDepartment,
            $companyId,
        )['report'];
    }

    /**
     * Mengembalikan laporan beserta subtotal presisi BCMath dan koleksi akun yang sudah dimuat
     * agar kalkulator rekonsiliasi MPM tidak menjalankan query ulang atau kehilangan presisi float.
     *
     * @return array{
     *     report: array{
     *         sections: list<array{category: string, subtotal: string, accounts: array<int, array<string, mixed>>}>,
     *         totals: array<string, float|int>
     *     },
     *     decimal_totals: array<string, string>,
     *     current_accounts: Collection<int, Account>,
     *     comparison_accounts: Collection<int, Account>
     * }
     */
    public function buildDetailed(
        int $fiscalYearId,
        ?int $comparisonFiscalYearId = null,
        ?int $branchId = null,
        ?int $departmentId = null,
        bool $withoutDepartment = false,
        ?int $companyId = null,
    ): array {
        $load = fn (int $yearId): Collection => $this->reports->getProfitLossAccounts(
            $yearId,
            $branchId,
            $departmentId,
            $withoutDepartment,
            $companyId,
        );

        $current = $load($fiscalYearId);
        $comparison = $comparisonFiscalYearId ? $load($comparisonFiscalYearId) : new Collection;

        $rows = array_fill_keys(IncomeStatementCategoryResolver::CATEGORIES, []);
        $sums = array_fill_keys(IncomeStatementCategoryResolver::CATEGORIES, '0');
        $comparisonSums = $sums;

        foreach ($current as $account) {
            $category = $this->categories->resolve($account);
            $amount = self::profitEffect($account);

            $rows[$category][$account->id] = $this->row($account, $account->parent_id, $amount);
            $sums[$category] = bcadd($sums[$category], $amount, self::SCALE);
        }

        $counterparts = $this->currentCounterparts($comparison, $current);

        // Tahun pembanding memakai kategori di versi COA-nya sendiri. Akun tanpa padanan di kategori yang sama tetap
        // mendapat baris sendiri, supaya jumlah baris selalu sama dengan subtotalnya.
        foreach ($comparison as $account) {
            $category = $this->categories->resolve($account);
            $amount = self::profitEffect($account);
            $comparisonSums[$category] = bcadd($comparisonSums[$category], $amount, self::SCALE);

            $rowId = $counterparts[$account->id] ?? $account->id;

            if (! isset($rows[$category][$rowId])) {
                if (bccomp($amount, '0', self::SCALE) === 0) {
                    continue;
                }

                $rowId = $account->id;
                $rows[$category][$rowId] = $this->row(
                    $account,
                    $counterparts[$account->parent_id] ?? $account->parent_id,
                    '0',
                );
            }

            $rows[$category][$rowId]['comparison_balance'] = bcadd(
                $rows[$category][$rowId]['comparison_balance'],
                $amount,
                self::SCALE,
            );
        }

        ['report' => $report, 'decimal_totals' => $decimalTotals] = $this->statement($rows, $sums, $comparisonSums);

        return [
            'report' => $report,
            'decimal_totals' => $decimalTotals,
            'current_accounts' => $current,
            'comparison_accounts' => $comparison,
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, string>  $sums
     * @param  array<string, string>  $comparisonSums
     * @return array{
     *     report: array{
     *         sections: list<array{category: string, subtotal: string, accounts: array<int, array<string, mixed>>}>,
     *         totals: array<string, float|int>
     *     },
     *     decimal_totals: array<string, string>
     * }
     */
    private function statement(array $rows, array $sums, array $comparisonSums): array
    {
        $sections = [];
        $totals = [];
        $decimalTotals = [];
        $running = '0';
        $comparisonRunning = '0';

        foreach (self::SUBTOTALS as $category => $subtotal) {
            $running = bcadd($running, $sums[$category], self::SCALE);
            $comparisonRunning = bcadd($comparisonRunning, $comparisonSums[$category], self::SCALE);

            $decimalTotals[$category] = $sums[$category];
            $decimalTotals["comparison_{$category}"] = $comparisonSums[$category];
            $decimalTotals[$subtotal] = $running;
            $decimalTotals["comparison_{$subtotal}"] = $comparisonRunning;

            $totals[$category] = (float) $sums[$category];
            $totals["comparison_{$category}"] = (float) $comparisonSums[$category];
            $totals[$subtotal] = (float) $running;
            $totals["comparison_{$subtotal}"] = (float) $comparisonRunning;

            $sections[] = [
                'category' => $category,
                'subtotal' => $subtotal,
                'accounts' => $this->reports->buildTree($this->treeElements($rows[$category])),
            ];
        }

        $this->reports->appendChangeMetrics($totals, [...array_keys(self::SUBTOTALS), ...array_values(self::SUBTOTALS)]);

        return [
            'report' => ['sections' => $sections, 'totals' => $totals],
            'decimal_totals' => $decimalTotals,
        ];
    }

    /**
     * Pendapatan dulu, lalu beban, masing-masing urut kode. Akun yang induknya berada di kategori lain tampil di
     * tingkat teratas, jadi setiap akun muncul tepat satu kali.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function treeElements(array $rows): array
    {
        $elements = array_map(static fn (array $row): array => [
            ...$row,
            'parent_id' => isset($rows[$row['parent_id']]) ? $row['parent_id'] : null,
            'balance' => (float) $row['balance'],
            'comparison_balance' => (float) $row['comparison_balance'],
        ], array_values($rows));

        usort($elements, static fn (array $a, array $b): int => (($a['type'] !== 'revenue') <=> ($b['type'] !== 'revenue'))
            ?: strcmp($a['code'], $b['code']));

        return $elements;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Account $account, ?int $parentId, string $balance): array
    {
        return [
            'id' => $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'level' => $account->level,
            'parent_id' => $parentId,
            'balance' => $balance,
            'comparison_balance' => '0',
        ];
    }

    /**
     * Padanan akun tahun pembanding di COA tahun berjalan: Pemetaan Akun dulu, lalu kode yang sama. Pemetaan split
     * tidak menyimpan bobot, jadi saldonya masuk ke target pertama, sama seperti format standar.
     *
     * @param  Collection<int, Account>  $comparison
     * @param  Collection<int, Account>  $current
     * @return array<int, int> id akun pembanding => id akun berjalan
     */
    private function currentCounterparts(Collection $comparison, Collection $current): array
    {
        if ($comparison->isEmpty()) {
            return [];
        }

        $idsByCode = $current->pluck('id', 'code')->all();
        // Urutan menurun: pluck menyimpan nilai terakhir per sumber, yaitu pemetaan yang pertama dibuat.
        $mapped = AccountMapping::query()
            ->whereIn('source_account_id', $comparison->pluck('id'))
            ->whereIn('target_account_id', $current->pluck('id'))
            ->orderByDesc('id')
            ->pluck('target_account_id', 'source_account_id')
            ->all();

        $counterparts = [];

        foreach ($comparison as $account) {
            $id = $mapped[$account->id] ?? $idsByCode[$account->code] ?? null;

            if ($id !== null) {
                $counterparts[$account->id] = (int) $id;
            }
        }

        return $counterparts;
    }
}
