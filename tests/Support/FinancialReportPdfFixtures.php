<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Testing\TestResponse;

/**
 * Fixture tes PDF laporan keuangan (#2264). Dimuat lewat require_once dari berkas tes; memakai `docPdfText()` dari
 * DocumentPdfFixtures.
 */
const FIN_PDF_PERMISSIONS = [
    'trial-balance' => 'trial_balance_report',
    'balance-sheet' => 'balance_sheet_report',
    'income-statement' => 'income_statement_report',
    'cash-flow' => 'cash_flow_report',
    'comparative' => 'comparative_report',
    'profit-loss-by-department' => 'income_statement_report',
];

/** kode => [nama, tipe, sub tipe, saldo normal, kode induk, akun kas] */
const FIN_PDF_ACCOUNTS = [
    '10000' => ['Aset', 'asset', null, 'debit', null, false],
    '11000' => ['Aset Lancar', 'asset', 'current_asset', 'debit', '10000', false],
    '11100' => ['Kas dan Bank', 'asset', 'current_asset', 'debit', '11000', true],
    '12100' => ['Peralatan Kantor', 'asset', 'non_current_asset', 'debit', '10000', false],
    '20000' => ['Liabilitas', 'liability', null, 'credit', null, false],
    '21000' => ['Utang Usaha', 'liability', 'current_liability', 'credit', '20000', false],
    '30000' => ['Ekuitas', 'equity', null, 'credit', null, false],
    '31000' => ['Modal Disetor', 'equity', null, 'credit', '30000', false],
    '32000' => ['Laba Ditahan', 'equity', null, 'credit', '30000', false],
    '40000' => ['Pendapatan', 'revenue', null, 'credit', null, false],
    '41000' => ['Penjualan Barang', 'revenue', null, 'credit', '40000', false],
    '42000' => ['Pendapatan Jasa', 'revenue', null, 'credit', '40000', false],
    '50000' => ['Beban', 'expense', null, 'debit', null, false],
    '51000' => ['Beban Gaji', 'expense', null, 'debit', '50000', false],
    '52300' => ['Beban Bunga Sewa', 'expense', null, 'debit', '50000', false],
];

/**
 * Tahun fiskal beserta COA aktifnya.
 *
 * @return array{year: FiscalYear, accounts: array<int|string, Account>}
 */
function finPdfYear(string $year): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => $year, 'start_date' => "{$year}-01-01", 'end_date' => "{$year}-12-31", 'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = [];

    foreach (FIN_PDF_ACCOUNTS as $code => [$name, $type, $subType, $normal, $parent, $isCash]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => (string) $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normal,
            'parent_id' => $parent !== null ? $accounts[$parent]->id : null,
            'level' => $parent !== null ? $accounts[$parent]->level + 1 : 1,
            'is_cash_flow' => $isCash,
        ]);
    }

    return ['year' => $fiscalYear, 'accounts' => $accounts];
}

/**
 * Jurnal posted dua baris.
 *
 * @param  array{year: FiscalYear, accounts: array<int|string, Account>}  $year
 */
function finPdfPost(
    array $year,
    string $debitCode,
    string $creditCode,
    string $amount,
    ?Branch $branch = null,
    ?Department $department = null,
    ?Company $company = null,
): void {
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $year['year']->id,
        'company_id' => $company->id ?? $branch?->company_id,
        'entry_date' => "{$year['year']->name}-06-15",
        'reference' => null,
        'status' => 'posted',
        'journal_type' => 'general',
    ]);

    foreach ([[$debitCode, $amount, 0], [$creditCode, 0, $amount]] as [$code, $debit, $credit]) {
        $account = $year['accounts'][$code];
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'branch_id' => $branch?->id,
            'department_id' => in_array($account->type, ['revenue', 'expense'], true) ? $department?->id : null,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }
}

/**
 * Dua tahun berisi angka sen, saldo negatif, dua cabang, dan dua departemen. Di cabang Selatan beban lebih besar
 * daripada pendapatan, sehingga labanya negatif.
 *
 * @return array{
 *     previous: array{year: FiscalYear, accounts: array<int|string, Account>},
 *     current: array{year: FiscalYear, accounts: array<int|string, Account>},
 *     north: Branch, south: Branch, retail: Department, project: Department,
 * }
 */
function finPdfWorld(): array
{
    $company = docPdfDefaultCompany();
    $north = Branch::factory()->create(['name' => 'Cabang Utara', 'company_id' => $company->id]);
    $south = Branch::factory()->create(['name' => 'Cabang Selatan', 'company_id' => $company->id]);
    $retail = Department::factory()->create(['name' => 'Divisi Ritel']);
    $project = Department::factory()->create(['name' => 'Divisi Proyek']);

    $previous = finPdfYear('2025');
    finPdfPost($previous, '11100', '31000', '10000000.00', $north);
    finPdfPost($previous, '11100', '41000', '3000000.50', $north, $retail);
    finPdfPost($previous, '51000', '11100', '1250000.25', $south, $project);

    $current = finPdfYear('2026');
    finPdfPost($current, '11100', '41000', '4500000.75', $north, $retail);
    finPdfPost($current, '11100', '42000', '2000000.00', $south, $project);
    finPdfPost($current, '51000', '11100', '1800000.10', $north, $retail);
    finPdfPost($current, '52300', '21000', '5250000.00', $south);
    finPdfPost($current, '12100', '11100', '1000000.00', $north);

    return [
        'previous' => $previous,
        'current' => $current,
        'north' => $north,
        'south' => $south,
        'retail' => $retail,
        'project' => $project,
    ];
}

/**
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 */
function finPdfDownload(string $report, array $filters, string $locale = 'en', array $headers = []): TestResponse
{
    return test()->postJson("/api/reports/{$report}/export/pdf", $filters, ['X-Locale' => $locale, ...$headers]);
}

/**
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 */
function finPdfText(string $report, array $filters, string $locale = 'en', array $headers = []): string
{
    return docPdfText((string) finPdfDownload($report, $filters, $locale, $headers)->assertOk()->getContent());
}

/**
 * Isi laporan dari endpoint JSON yang dipakai layar.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<string, mixed>
 */
function finPdfScreen(string $report, array $filters, array $headers = []): array
{
    return test()->getJson("/api/reports/{$report}?" . http_build_query($filters), $headers)->assertOk()->json();
}

/**
 * Angka menurut aturan layar: tanpa desimal bila bulat, selain itu dua desimal.
 */
function finPdfAmount(float|int $value, int $decimals = 2): string
{
    $text = number_format($value, $decimals, ',', '.');

    return str_ends_with($text, ',00') ? substr($text, 0, -3) : $text;
}

function finPdfDash(float|int $value, int $decimals = 2): string
{
    return (float) $value === 0.0 ? '-' : finPdfAmount($value, $decimals);
}

/**
 * Nilai, pembanding, perubahan, dan persentase seperti kolom di layar.
 */
function finPdfCompared(float|int $value, float|int $comparison, float|int $change, float|int $percentage, bool $showComparison): string
{
    return $showComparison ? implode(' ', [
        finPdfAmount($value),
        finPdfAmount($comparison),
        finPdfAmount($change),
        (float) $comparison === 0.0 ? '—' : number_format($percentage, 1, ',', '.') . '%',
    ]) : finPdfAmount($value);
}

/**
 * Semua baris (akun, total, ringkasan) yang harus tercetak menurut respons JSON, dengan label bahasa Inggris.
 *
 * @param  array<string, mixed>  $json
 * @return list<string>
 */
function finPdfExpectedRows(string $report, array $json): array
{
    $data = $json['report'];
    $showComparison = ($json['comparisonYearId'] ?? null) !== null;
    $total = fn (string $label, string $key): string => $label . ' ' . finPdfCompared(
        $data['totals'][$key],
        $data['totals']["comparison_{$key}"],
        $data['totals']["change_{$key}"],
        $data['totals']["change_percentage_{$key}"],
        $showComparison,
    );
    $tree = function (array $nodes) use (&$tree, $showComparison): array {
        $rows = [];
        foreach ($nodes as $node) {
            $rows[] = "{$node['code']} {$node['name']} " . finPdfCompared(
                $node['balance'],
                $node['comparison_balance'],
                $node['change'],
                $node['change_percentage'],
                $showComparison,
            );
            array_push($rows, ...$tree($node['children'] ?? []));
        }

        return $rows;
    };
    $flat = fn (string $debit, string $credit, int $decimals): array => [
        ...array_map(fn (array $row): string => implode(' ', [
            $row['code'],
            $row['name'],
            ucfirst($row['type']),
            finPdfDash($row[$debit], $decimals),
            finPdfDash($row[$credit], $decimals),
        ]), $data),
        'Total ' . finPdfAmount(array_sum(array_column($data, $debit)), $decimals) . ' ' . finPdfAmount(array_sum(array_column($data, $credit)), $decimals),
    ];

    if (isset($data['sections'])) {
        $labels = [
            'operating' => ['Operating', 'Operating Profit'],
            'investing' => ['Investing', 'Profit Before Financing and Income Taxes'],
            'financing' => ['Financing', 'Profit Before Income Taxes'],
            'income_tax' => ['Income Tax', 'Profit from Continuing Operations'],
            'discontinued' => ['Discontinued Operations', 'Net Profit'],
        ];

        return array_merge(...array_map(fn (array $section): array => [
            ...$tree($section['accounts']),
            $total('Total ' . $labels[$section['category']][0], $section['category']),
            $total($labels[$section['category']][1], $section['subtotal']),
        ], $data['sections']));
    }

    return match ($report) {
        'trial-balance' => $flat('debit', 'credit', 0),
        'balance-sheet' => [
            ...$tree([...$data['assets'], ...$data['liabilities'], ...$data['equity']]),
            $total('Total Assets', 'assets'),
            $total('Total Liabilities', 'liabilities'),
            $total('Total Equity', 'equity'),
            'Total Liabilities & Equity ' . finPdfAmount($data['totals']['liabilities'] + $data['totals']['equity']),
        ],
        'income-statement' => [
            ...$tree([...$data['revenues'], ...$data['expenses']]),
            $total('Total Revenue', 'revenue'),
            $total('Total Expense', 'expense'),
            $total('Net Income', 'net_income'),
        ],
        'cash-flow' => [
            ...$flat('inflow', 'outflow', 2),
            'Cash at Beginning of Period ' . finPdfAmount($json['opening_cash_balance']),
            'Net Increase/Decrease in Cash ' . finPdfAmount($json['net_change']),
            'Cash at End of Period ' . finPdfAmount($json['closing_cash_balance']),
            'Net Cash from Operating Activities ' . finPdfAmount($json['activities']['operating']),
            'Net Cash from Investing Activities ' . finPdfAmount($json['activities']['investing']),
            'Net Cash from Financing Activities ' . finPdfAmount($json['activities']['financing']),
        ],
        'comparative' => [
            ...$tree([...$data['assets'], ...$data['liabilities'], ...$data['equity'], ...$data['revenues'], ...$data['expenses']]),
            $total('Total Assets', 'assets'),
            $total('Total Liabilities', 'liabilities'),
            $total('Total Equity', 'equity'),
            $total('Total Revenue', 'revenues'),
            $total('Total Expense', 'expenses'),
        ],
        'profit-loss-by-department' => array_map(
            fn (array $row): string => $row[0] . ' ' . implode(' ', array_map(
                finPdfDash(...),
                [...array_map(fn (array $department) => $row[1]['by_department'][$department['key']], $data['departments']), $row[1]['total']],
            )),
            [
                ...array_map(fn (array $row): array => ["{$row['code']} {$row['name']}", $row], [...$data['revenues'], ...$data['expenses']]),
                ['Total Revenue', $data['totals']['revenue']],
                ['Total Expense', $data['totals']['expense']],
                ['Net Income', $data['totals']['net_income']],
            ],
        ),
    };
}
