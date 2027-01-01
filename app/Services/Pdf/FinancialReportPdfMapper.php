<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\FinancialReportDocument;
use App\DTOs\Reports\FinancialReportFilters;
use App\Models\Branch;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\Setting;
use App\Support\LocaleJsonTranslator;

/**
 * Memetakan isi laporan keuangan (sama dengan yang dikirim ke layar) ke {@see FinancialReportDocument} dalam bahasa
 * request aktif. Label diambil dari kunci terjemahan yang dipakai halaman laporannya.
 *
 * @phpstan-import-type PdfField from \App\DTOs\Pdf\BusinessDocument
 * @phpstan-import-type ReportColumn from FinancialReportDocument
 * @phpstan-import-type ReportRow from FinancialReportDocument
 * @phpstan-import-type ReportTable from FinancialReportDocument
 */
final class FinancialReportPdfMapper
{
    public const TRIAL_BALANCE = 'trial-balance';

    public const BALANCE_SHEET = 'balance-sheet';

    public const INCOME_STATEMENT = 'income-statement';

    public const INCOME_STATEMENT_PSAK118 = 'income-statement-psak118';

    public const CASH_FLOW = 'cash-flow';

    public const COMPARATIVE = 'comparative';

    public const PROFIT_LOSS_BY_DEPARTMENT = 'profit-loss-by-department';

    private const TITLES = [
        self::TRIAL_BALANCE => 'menu.trial_balance_report',
        self::BALANCE_SHEET => 'menu.balance_sheet_report',
        self::INCOME_STATEMENT => 'menu.income_statement_report',
        self::INCOME_STATEMENT_PSAK118 => 'menu.income_statement_report',
        self::CASH_FLOW => 'menu.cash_flow_report',
        self::COMPARATIVE => 'page.comparative.title',
        self::PROFIT_LOSS_BY_DEPARTMENT => 'menu.profit_loss_by_department_report',
    ];

    private const WITH_COMPARISON = [
        self::BALANCE_SHEET,
        self::INCOME_STATEMENT,
        self::INCOME_STATEMENT_PSAK118,
        self::COMPARATIVE,
    ];

    /** Bagian konfigurasi arus kas yang di layar tampil sebagai kartu aktivitas, bukan di ringkasan. */
    private const CASH_FLOW_ACTIVITY_SECTIONS = [
        'operating_header',
        'investing_header',
        'financing_header',
        'operating_cash_flow',
        'investing_cash_flow',
        'financing_cash_flow',
    ];

    public function __construct(
        private readonly DocumentValueFormatter $format,
        private readonly FinancialReportLayout $layout,
    ) {}

    /**
     * @param  key-of<self::TITLES>  $report
     * @param  array<string, mixed>  $data  isi laporan seperti pada respons JSON halamannya
     */
    public function map(string $report, FinancialReportFilters $filters, array $data): FinancialReportDocument
    {
        $number = ReportNumberFormatter::fromSettings();
        $showComparison = $filters->comparisonYearId !== null;
        $departmentSelection = $report === self::PROFIT_LOSS_BY_DEPARTMENT
            ? $this->selectedProfitLossDepartments($data['report'], $filters->departmentKeys)
            : null;
        $tables = match ($report) {
            self::TRIAL_BALANCE => $this->trialBalance($number, $data),
            self::BALANCE_SHEET => $this->balanceSheet($number, $data, $showComparison),
            self::INCOME_STATEMENT => $this->incomeStatement($number, $data, $showComparison),
            self::INCOME_STATEMENT_PSAK118 => $this->psak118($number, $data['report'], $showComparison, $data['management_performance_measures'] ?? []),
            self::CASH_FLOW => $this->cashFlow($number, $data),
            self::COMPARATIVE => $this->statementSections($number, $data['report'], $showComparison, [
                'assets' => 'assets',
                'liabilities' => 'liabilities',
                'equity' => 'equity',
                'revenue' => 'revenues',
                'expense' => 'expenses',
            ]),
            self::PROFIT_LOSS_BY_DEPARTMENT => $this->profitLossByDepartment(
                $number,
                $data['report'],
                $departmentSelection['departments'],
                $departmentSelection['isSubset'],
            ),
        };
        ['tables' => $tables, 'orientation' => $orientation] = $this->layout->fit($tables);
        $fiscalYear = FiscalYear::query()->findOrFail($filters->fiscalYearId);

        return new FinancialReportDocument(
            title: $this->t(self::TITLES[$report]),
            number: $fiscalYear->name,
            details: $this->details($report, $filters, $fiscalYear, $departmentSelection),
            note: $report === self::INCOME_STATEMENT_PSAK118 ? $this->t('psak118.note') : null,
            tables: $tables,
            orientation: $orientation,
        );
    }

    /**
     * @param  array{departments: list<array{key: string, id: int|null, name: string|null}>, isSubset: bool}|null  $departmentSelection
     * @return list<PdfField>
     */
    private function details(
        string $report,
        FinancialReportFilters $filters,
        FiscalYear $fiscalYear,
        ?array $departmentSelection = null,
    ): array {
        $isIncomeStatement = in_array($report, [self::INCOME_STATEMENT, self::INCOME_STATEMENT_PSAK118], true);
        $comparisonYear = $filters->comparisonYearId !== null ? FiscalYear::query()->find($filters->comparisonYearId) : null;
        $currency = trim((string) (Setting::getManyCached()['currency'] ?? ''));
        $printedAt = now();
        $selectedDepartmentSummary = $departmentSelection !== null && $departmentSelection['isSubset']
            ? ($departmentSelection['departments'] !== []
                ? implode(', ', array_map(
                    fn (array $department): string => $department['name'] ?? $this->t('column.without_department'),
                    $departmentSelection['departments'],
                ))
                : $this->t('reports.financial.none'))
            : null;

        return [
            $this->field('column.fiscal_year', $this->fiscalYear($fiscalYear)),
            ...(in_array($report, self::WITH_COMPARISON, true) ? [$this->field(
                'financial_reports.pdf.comparison_year',
                $comparisonYear ? $this->fiscalYear($comparisonYear) : $this->t('reports.financial.none'),
            )] : []),
            $this->field('column.branch', $filters->branchId !== null
                ? (string) Branch::query()->whereKey($filters->branchId)->value('name')
                : $this->t('column.all_branches')),
            ...($isIncomeStatement ? [
                $this->field('column.department', match (true) {
                    $filters->withoutDepartment => $this->t('column.without_department'),
                    $filters->departmentId !== null => (string) Department::query()->whereKey($filters->departmentId)->value('name'),
                    default => $this->t('column.all_departments'),
                }),
                $this->field('psak118.presentation.label', $this->t(
                    'psak118.presentation.' . ($report === self::INCOME_STATEMENT_PSAK118 ? 'psak118' : 'standard'),
                )),
            ] : []),
            ...($selectedDepartmentSummary !== null ? [$this->field('column.department', $selectedDepartmentSummary)] : []),
            ...($currency !== '' ? [$this->field('document_pdf.label.currency', $currency)] : []),
            // Zona waktu ikut dicetak karena jam server belum tentu sama dengan jam pengguna.
            $this->field('financial_reports.pdf.printed_at', $this->format->date($printedAt) . ' ' . $printedAt->format('H:i T')),
        ];
    }

    private function fiscalYear(FiscalYear $year): string
    {
        return "{$year->name} ({$this->format->date($year->start_date)} - {$this->format->date($year->end_date)})";
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ReportTable>
     */
    private function incomeStatement(ReportNumberFormatter $number, array $data, bool $showComparison): array
    {
        $totals = $data['report']['totals'];
        $label = fn (string $key): string => $this->t("reports.financial.income_statement.{$key}");

        return [
            ...$this->statementSections($number, $data['report'], $showComparison, [
                'revenue' => 'revenues',
                'expense' => 'expenses',
            ], ['revenues' => 'revenue', 'expenses' => 'expense']),
            $this->table($this->t('reports.financial.summary'), $this->statementColumns($showComparison), [
                $this->totalsRow($number, $label('total_revenue'), $totals, 'revenue', $showComparison, 'account'),
                $this->totalsRow($number, $label('total_expense'), $totals, 'expense', $showComparison, 'account'),
                $this->totalsRow($number, $label('net_income'), $totals, 'net_income', $showComparison, 'grand'),
            ]),
            ...$this->computedSections($number, $label('summary'), $data['computed_sections']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ReportTable>
     */
    private function balanceSheet(ReportNumberFormatter $number, array $data, bool $showComparison): array
    {
        $totals = $data['report']['totals'];
        $label = fn (string $key): string => $this->t("reports.financial.balance_sheet.{$key}");
        $liabilitiesAndEquity = $totals['liabilities'] + $totals['equity'];
        $difference = abs($totals['assets'] - $liabilitiesAndEquity);

        return [
            ...$this->statementSections($number, $data['report'], $showComparison, [
                'assets' => 'assets',
                'liabilities' => 'liabilities',
                'equity' => 'equity',
            ]),
            $this->valueTable($this->t('reports.financial.summary'), [
                [$label('total_assets'), $number->amount($totals['assets']), 'total'],
                [$label('total_liabilities_equity'), $number->amount($liabilitiesAndEquity), 'total'],
                // Batas toleransi sama dengan lencana Seimbang di layar.
                ...($difference >= 1 ? [["{$label('unbalanced')} - {$label('difference')}", $number->amount($difference), 'grand']] : []),
            ]),
            ...$this->computedSections($number, $label('position_summary'), $data['computed_sections']),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<array<string, mixed>>  $measures
     * @return list<ReportTable>
     */
    private function psak118(ReportNumberFormatter $number, array $report, bool $showComparison, array $measures = []): array
    {
        $tables = [];

        foreach ($report['sections'] as ['category' => $category, 'subtotal' => $subtotal, 'accounts' => $accounts]) {
            $title = $this->t("psak118.category.{$category}");
            $tables[] = $this->table($title, $this->statementColumns($showComparison), [
                ...$this->accountRows($number, $accounts, $showComparison),
                $this->totalsRow($number, "{$this->t('column.total')} {$title}", $report['totals'], $category, $showComparison, 'total'),
                $this->totalsRow($number, $this->t("psak118.subtotal.{$subtotal}"), $report['totals'], $subtotal, $showComparison, 'grand'),
            ], $accounts === [] ? $this->t('reports.financial.no_accounts') : null);
        }

        if ($measures !== []) {
            array_push($tables, ...$this->psak118MpmTables($number, $measures, $showComparison));
        }

        return $tables;
    }

    /**
     * Tabel rekonsiliasi opsional UKTM / MPM di bawah laporan PSAK 118. Tidak ditambahkan bila perusahaan belum
     * memiliki MPM aktif sehingga hasil PDF bawaan tetap identik.
     *
     * @param  list<array<string, mixed>>  $measures
     * @return list<ReportTable>
     */
    private function psak118MpmTables(ReportNumberFormatter $number, array $measures, bool $showComparison): array
    {
        $tables = [];
        $sectionTitle = $this->t('psak118.mpm.section_title');

        foreach ($measures as $measure) {
            $rows = [
                $this->row([
                    '',
                    $this->t("psak118.subtotal.{$measure['base_subtotal']}"),
                    ...$this->comparedAmounts(
                        $number,
                        $measure['base_amount'],
                        $measure['comparison_base_amount'] ?? '0.00',
                        $measure['change_base_amount'] ?? '0.00',
                        $measure['change_percentage_base_amount'] ?? 0,
                        $showComparison,
                    ),
                ], style: 'group'),
            ];

            foreach ($measure['adjustments'] ?? [] as $adjustment) {
                $prefix = ($adjustment['sign'] ?? 'add') === 'subtract' ? '-' : '+';
                $codes = implode(', ', $adjustment['account_codes'] ?? []);

                $rows[] = $this->row([
                    $codes,
                    "{$prefix} {$adjustment['label']}",
                    ...$this->comparedAmounts(
                        $number,
                        $adjustment['signed_amount'],
                        $adjustment['comparison_signed_amount'] ?? '0.00',
                        $adjustment['change_signed_amount'] ?? '0.00',
                        $adjustment['change_percentage_signed_amount'] ?? 0,
                        $showComparison,
                    ),
                ], depth: 1);
            }

            $rows[] = $this->row([
                '',
                $this->t('psak118.mpm.total_adjustments'),
                ...$this->comparedAmounts(
                    $number,
                    $measure['adjustments_total'],
                    $measure['comparison_adjustments_total'] ?? '0.00',
                    $measure['change_adjustments_total'] ?? '0.00',
                    $measure['change_percentage_adjustments_total'] ?? 0,
                    $showComparison,
                ),
            ], style: 'total');

            $rows[] = $this->row([
                $measure['code'],
                $measure['name'],
                ...$this->comparedAmounts(
                    $number,
                    $measure['mpm_amount'],
                    $measure['comparison_mpm_amount'] ?? '0.00',
                    $measure['change_mpm_amount'] ?? '0.00',
                    $measure['change_percentage_mpm_amount'] ?? 0,
                    $showComparison,
                ),
            ], style: 'grand');

            $tables[] = $this->table(
                "{$sectionTitle} — {$measure['code']} {$measure['name']}",
                $this->statementColumns($showComparison),
                $rows,
            );
        }

        return $tables;
    }

    /**
     * Neraca saldo di layar dibulatkan ke angka bulat; PDF mengikutinya.
     *
     * @param  array<string, mixed>  $data
     * @return list<ReportTable>
     */
    private function trialBalance(ReportNumberFormatter $number, array $data): array
    {
        $totalDebit = array_sum(array_column($data['report'], 'debit'));
        $totalCredit = array_sum(array_column($data['report'], 'credit'));
        $difference = abs($totalDebit - $totalCredit);
        $types = $this->accountTypes();
        $rows = array_map(fn (array $row): array => $this->row([
            $row['code'],
            $row['name'],
            $types[$row['type']] ?? $row['type'],
            $number->amountOrDash($row['debit'], wholeNumber: true),
            $number->amountOrDash($row['credit'], wholeNumber: true),
        ], $row['level'] - 1), array_values($data['report']));

        return [
            $this->table($this->t('menu.trial_balance_report'), [
                ...$this->accountColumns(withType: true),
                $this->column('column.debit', 'amount'),
                $this->column('column.credit', 'amount'),
            ], $rows === [] ? [] : [
                ...$rows,
                $this->row([
                    '',
                    $this->t('column.total'),
                    '',
                    $number->amount($totalDebit, wholeNumber: true),
                    $number->amount($totalCredit, wholeNumber: true),
                ], style: 'grand'),
            ], $rows === [] ? $this->t('table.no_data') : null),
            ...($difference >= 0.01 ? [$this->valueTable($this->t('reports.financial.balance_sheet.unbalanced'), [
                [$this->t('reports.financial.balance_sheet.difference'), $number->amount($difference, wholeNumber: true), 'grand'],
            ])] : []),
            ...$this->computedSections($number, $this->t('financial_reports.pdf.trial_balance_summary'), $data['computed_sections']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<ReportTable>
     */
    private function cashFlow(ReportNumberFormatter $number, array $data): array
    {
        $label = fn (string $key): string => $this->t("reports.cashFlowActivities.{$key}");
        $section = fn (string $key): string => $this->t("reports.sections.{$key}");
        $netChange = $number->amount($data['net_change']);
        $types = $this->accountTypes();
        $parentIds = array_flip(array_filter(array_column($data['report'], 'parent_id')));
        $rows = array_map(fn (array $row): array => $this->row([
            $row['code'],
            $row['name'],
            $types[$row['type']] ?? $row['type'],
            $number->amountOrDash($row['inflow']),
            $number->amountOrDash($row['outflow']),
        ], $row['level'] - 1, isset($parentIds[$row['id']]) ? 'group' : 'account'), array_values($data['report']));

        return [
            $this->valueTable($this->t('reports.financial.summary'), [
                [$section('opening_cash_balance'), $number->amount($data['opening_cash_balance']), 'account'],
                [$section('net_change'), $netChange, 'account'],
                [$section('closing_cash_balance'), $number->amount($data['closing_cash_balance']), 'grand'],
            ]),
            $this->valueTable($label('title'), [
                [$section('operating_cash_flow'), $number->amount($data['activities']['operating']), 'account'],
                [$section('investing_cash_flow'), $number->amount($data['activities']['investing']), 'account'],
                [$section('financing_cash_flow'), $number->amount($data['activities']['financing']), 'account'],
                [$section('net_change'), $netChange, 'grand'],
            ]),
            ...$this->computedSections($number, $label('summary'), array_filter(
                $data['computed_sections'],
                fn (array $row): bool => ! in_array($row['code'], self::CASH_FLOW_ACTIVITY_SECTIONS, true),
            )),
            $this->table($label('detail'), [
                ...$this->accountColumns(withType: true),
                $this->column('reports.cashFlowActivities.inflow', 'amount'),
                $this->column('reports.cashFlowActivities.outflow', 'amount'),
            ], $rows === [] ? [] : [
                ...$rows,
                $this->row([
                    '',
                    $this->t('column.total'),
                    '',
                    $number->amount(array_sum(array_column($data['report'], 'inflow'))),
                    $number->amount(array_sum(array_column($data['report'], 'outflow'))),
                ], style: 'grand'),
            ], $rows === [] ? $label('empty') : null),
        ];
    }

    /**
     * Departemen yang tidak muat di satu halaman mendatar dilanjutkan di halaman baru yang mengulang kolom kode dan nama.
     * Kolom Total (atau Total Keseluruhan saat sebagian kolom dipilih) selalu yang terakhir, seperti di layar.
     *
     * @param  array<string, mixed>  $report
     * @param  list<array{key: string, id: int|null, name: string|null}>  $departments
     * @return list<ReportTable>
     */
    private function profitLossByDepartment(
        ReportNumberFormatter $number,
        array $report,
        array $departments,
        bool $isSubset,
    ): array {
        $label = fn (string $key): string => $this->t("reports.financial.profit_loss_by_department.{$key}");
        $columns = [
            ...array_map(fn (array $department): array => [
                'label' => $department['name'] ?? $this->t('column.without_department'),
                'kind' => 'amount',
            ], $departments),
            $this->column($isSubset ? 'financial_reports.pdf.overall_total' : 'column.total', 'amount'),
        ];
        $keys = array_column($departments, 'key');
        $amounts = fn (array $source): array => [
            ...array_map(fn (string $key): string => $number->amountOrDash($source['by_department'][$key] ?? 0), $keys),
            $number->amountOrDash($source['total']),
        ];
        $sections = array_map(fn (array $section): array => [
            'title' => $this->t($section['title']),
            'accounts' => $section['accounts'],
            'amounts' => array_map($amounts, $section['accounts']),
            'totals' => array_map(fn (array $total): array => [$total[0], $amounts($report['totals'][$total[1]]), $total[2]], $section['totals']),
        ], [
            [
                'title' => 'reports.financial.section.revenue',
                'accounts' => $report['revenues'],
                'totals' => [[$label('subtotal_revenue'), 'revenue', 'total']],
            ],
            [
                'title' => 'reports.financial.section.expense',
                'accounts' => $report['expenses'],
                'totals' => [[$label('subtotal_expense'), 'expense', 'total'], [$label('net_income'), 'net_income', 'grand']],
            ],
        ]);

        $perPage = $this->layout->amountColumnsPerPage(
            array_column([...$report['revenues'], ...$report['expenses']], 'code'),
            array_merge(...array_merge(...array_map(
                fn (array $section): array => [...$section['amounts'], ...array_column($section['totals'], 1)],
                $sections,
            ))),
        );
        // Dibagi rata supaya halaman terakhir tidak hanya berisi satu kolom sempit.
        $pageCount = (int) ceil(count($columns) / $perPage);
        $perPage = (int) ceil(count($columns) / $pageCount);
        $tables = [];

        for ($offset = 0; $offset < count($columns); $offset += $perPage) {
            $lastDepartment = min($offset + $perPage, count($keys));
            $range = $pageCount > 1 && $lastDepartment > $offset ? ' - ' . LocaleJsonTranslator::get('financial_reports.pdf.departments', [
                'from' => $offset + 1,
                'to' => $lastDepartment,
                'total' => count($keys),
            ]) : '';

            foreach ($sections as $index => $section) {
                $tables[] = $this->table(
                    $section['title'] . $range,
                    [...$this->accountColumns(), ...array_slice($columns, $offset, $perPage)],
                    [
                        ...array_map(fn (array $account, array $cells): array => $this->row(
                            [$account['code'], $account['name'], ...array_slice($cells, $offset, $perPage)],
                            $account['level'] - 1,
                        ), $section['accounts'], $section['amounts']),
                        ...array_map(fn (array $total): array => $this->row(
                            ['', $total[0], ...array_slice($total[1], $offset, $perPage)],
                            style: $total[2],
                        ), $section['totals']),
                    ],
                    $section['accounts'] === [] ? $label('empty') : null,
                    newPage: $offset > 0 && $index === 0,
                );
            }
        }

        return $tables;
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  list<string>|null  $selectedKeys
     * @return array{departments: list<array{key: string, id: int|null, name: string|null}>, isSubset: bool}
     */
    private function selectedProfitLossDepartments(array $report, ?array $selectedKeys): array
    {
        /** @var list<array{key: string, id: int|null, name: string|null}> $all */
        $all = array_values($report['departments']);

        if ($selectedKeys === null || $selectedKeys === []) {
            return ['departments' => $all, 'isSubset' => false];
        }

        $filtered = array_values(array_filter(
            $all,
            fn (array $department): bool => in_array($department['key'], $selectedKeys, true),
        ));

        return [
            'departments' => $filtered,
            'isSubset' => count($filtered) < count($all),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $sections  kunci label bagian => kunci akun di laporan
     * @param  array<string, string>  $totalKeys  kunci akun => kunci total, bila berbeda
     * @return list<ReportTable>
     */
    private function statementSections(
        ReportNumberFormatter $number,
        array $report,
        bool $showComparison,
        array $sections,
        array $totalKeys = [],
    ): array {
        $tables = [];

        foreach ($sections as $label => $key) {
            $title = $this->t("reports.financial.section.{$label}");
            $tables[] = $this->table($title, $this->statementColumns($showComparison), [
                ...$this->accountRows($number, $report[$key], $showComparison),
                $this->totalsRow(
                    $number,
                    "{$this->t('column.total')} {$title}",
                    $report['totals'],
                    $totalKeys[$key] ?? $key,
                    $showComparison,
                    'total',
                ),
            ], $report[$key] === [] ? $this->t('reports.financial.no_accounts') : null);
        }

        return $tables;
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @return list<ReportRow>
     */
    private function accountRows(ReportNumberFormatter $number, array $nodes, bool $showComparison, int $depth = 0): array
    {
        $rows = [];

        foreach ($nodes as $node) {
            $children = $node['children'] ?? [];
            $rows[] = $this->row([
                $node['code'],
                $node['name'],
                ...$this->comparedAmounts(
                    $number,
                    $node['balance'],
                    $node['comparison_balance'],
                    $node['change'],
                    $node['change_percentage'],
                    $showComparison,
                ),
            ], $depth, $children === [] ? 'account' : 'group');
            array_push($rows, ...$this->accountRows($number, $children, $showComparison, $depth + 1));
        }

        return $rows;
    }

    /**
     * @param  array<string, float|int>  $totals  berpola `{key}`, `comparison_{key}`, `change_{key}`, `change_percentage_{key}`
     * @param  'account'|'total'|'grand'  $style
     * @return ReportRow
     */
    private function totalsRow(
        ReportNumberFormatter $number,
        string $label,
        array $totals,
        string $key,
        bool $showComparison,
        string $style,
    ): array {
        return $this->row(['', $label, ...$this->comparedAmounts(
            $number,
            $totals[$key] ?? 0,
            $totals["comparison_{$key}"] ?? 0,
            $totals["change_{$key}"] ?? 0,
            $totals["change_percentage_{$key}"] ?? 0,
            $showComparison,
        )], style: $style);
    }

    /**
     * @return list<string>
     */
    private function comparedAmounts(
        ReportNumberFormatter $number,
        float|int|string $balance,
        float|int|string $comparison,
        float|int|string $change,
        float|int|string $percentage,
        bool $showComparison,
    ): array {
        return $showComparison ? [
            $number->amount($balance),
            $number->amount($comparison),
            $number->amount($change),
            $number->changePercentage($percentage, $comparison),
        ] : [$number->amount($balance)];
    }

    /**
     * Kartu ringkasan dari Konfigurasi Laporan.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return list<ReportTable> kosong bila tidak ada bagian yang dikonfigurasi
     */
    private function computedSections(ReportNumberFormatter $number, string $title, array $sections): array
    {
        usort($sections, fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);
        $rows = [];

        foreach ($sections as $section) {
            if ($section['section_type'] === 'separator') {
                continue;
            }

            $label = $this->t("reports.sections.{$section['code']}");
            $rows[] = [
                $label === "reports.sections.{$section['code']}" ? $section['name'] : $label,
                $section['section_type'] === 'header' ? '' : $number->amount($section['value']),
                match ($section['section_type']) {
                    'header' => 'group',
                    'subtotal' => 'total',
                    'total' => 'grand',
                    default => 'account',
                },
            ];
        }

        return $rows === [] ? [] : [$this->valueTable($title, $rows)];
    }

    /**
     * @param  list<array{string, string, 'account'|'group'|'total'|'grand'}>  $rows  label, nilai, gaya
     * @return ReportTable
     */
    private function valueTable(string $title, array $rows): array
    {
        return $this->table($title, [
            ['label' => '', 'kind' => 'name'],
            ['label' => '', 'kind' => 'amount'],
        ], array_map(fn (array $row): array => $this->row([$row[0], $row[1]], style: $row[2]), $rows));
    }

    /**
     * @param  list<ReportColumn>  $columns
     * @param  list<ReportRow>  $rows
     * @return ReportTable
     */
    private function table(string $title, array $columns, array $rows, ?string $empty = null, bool $newPage = false): array
    {
        return ['title' => $title, 'columns' => $columns, 'rows' => $rows, 'empty' => $empty, 'new_page' => $newPage];
    }

    /**
     * @param  list<string>  $cells
     * @param  'account'|'group'|'total'|'grand'  $style
     * @return ReportRow
     */
    private function row(array $cells, int $depth = 0, string $style = 'account'): array
    {
        return ['cells' => $cells, 'depth' => max(0, $depth), 'style' => $style];
    }

    /**
     * @return list<ReportColumn>
     */
    private function statementColumns(bool $showComparison): array
    {
        return [
            ...$this->accountColumns(),
            $this->column('reports.financial.column.current', 'amount'),
            ...($showComparison ? [
                $this->column('reports.financial.column.comparison', 'amount'),
                $this->column('reports.financial.column.change', 'amount'),
                $this->column('reports.financial.column.percentage', 'percent'),
            ] : []),
        ];
    }

    /**
     * @return list<ReportColumn>
     */
    private function accountColumns(bool $withType = false): array
    {
        return [
            $this->column('column.code', 'code'),
            $this->column('column.account_name', 'name'),
            ...($withType ? [$this->column('column.type', 'type')] : []),
        ];
    }

    /**
     * @param  'code'|'name'|'type'|'amount'|'percent'  $kind
     * @return ReportColumn
     */
    private function column(string $label, string $kind): array
    {
        return ['label' => $this->t($label), 'kind' => $kind];
    }

    /**
     * @return array<string, string>
     */
    private function accountTypes(): array
    {
        $types = ['asset', 'liability', 'equity', 'revenue', 'expense'];

        return array_combine($types, array_map(fn (string $type): string => $this->t("filter.account_type_{$type}"), $types));
    }

    /**
     * @return PdfField
     */
    private function field(string $label, string $value): array
    {
        return ['label' => $this->t($label), 'value' => $value];
    }

    private function t(string $key): string
    {
        return LocaleJsonTranslator::get($key);
    }
}
