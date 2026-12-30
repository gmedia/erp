<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\Accounting\IncomeStatementCategoryResolver;
use App\Services\Accounting\Psak118IncomeStatementBuilder;
use App\Services\FinancialReportService;
use App\Services\Operations\CoaIndustryPresetCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('reports');

const P118_URL = '/api/reports/income-statement';

/**
 * Tahun fiskal beserta versi COA aktifnya sendiri.
 */
function p118Coa(string $year): CoaVersion
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);

    return CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function p118Account(CoaVersion $coa, string $code, string $type, array $attributes = []): Account
{
    return Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => "Akun {$code}",
        'type' => $type,
        'normal_balance' => $type === 'revenue' ? 'credit' : 'debit',
        ...$attributes,
    ]);
}

/**
 * Jurnal posted satu baris untuk akun itu; `$amount` adalah pengaruhnya terhadap laba (positif = kredit).
 *
 * @param  array<string, mixed>  $entry
 * @param  array<string, mixed>  $line
 */
function p118Post(Account $account, string $amount, array $entry = [], array $line = []): void
{
    $isCredit = bccomp($amount, '0', 2) >= 0;
    $value = ltrim($amount, '-');
    $journal = JournalEntry::factory()->create([
        'fiscal_year_id' => $account->coaVersion->fiscal_year_id,
        'status' => 'posted',
        ...$entry,
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journal->id,
        'account_id' => $account->id,
        'debit' => $isCredit ? 0 : $value,
        'credit' => $isCredit ? $value : 0,
        ...$line,
    ]);
}

/**
 * COA preset lengkap (hanya pendapatan dan beban), dengan induk seperti di katalog.
 *
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, Account> akun daun per kode
 */
function p118PresetLeaves(CoaVersion $coa, array $nodes, ?int $parentId = null): array
{
    $leaves = [];

    foreach ($nodes as $node) {
        if (! in_array($node['type'], ['revenue', 'expense'], true)) {
            continue;
        }

        $account = p118Account($coa, $node['code'], $node['type'], [
            'normal_balance' => $node['normal_balance'],
            'level' => $node['level'],
            'parent_id' => $parentId,
        ]);

        $leaves += isset($node['children'])
            ? p118PresetLeaves($coa, $node['children'], $account->id)
            : [$node['code'] => $account];
    }

    return $leaves;
}

/**
 * @param  array<int, array<string, mixed>>  $nodes
 * @return array<string, array<string, mixed>> baris per kode akun
 */
function p118Flatten(array $nodes): array
{
    $rows = [];

    foreach ($nodes as $node) {
        expect($rows)->not->toHaveKey($node['code']);
        $rows[$node['code']] = $node;
        $rows += p118Flatten($node['children'] ?? []);
    }

    return $rows;
}

/**
 * @param  array<string, mixed>  $report
 * @return array<string, array<string, array<string, mixed>>> kategori => kode => baris
 */
function p118Rows(array $report): array
{
    return array_map(p118Flatten(...), array_column($report['sections'], 'accounts', 'category'));
}

/**
 * Laba rugi 2027 dengan satu akun di setiap kategori.
 *
 * @return array{coa: CoaVersion, accounts: array<string, Account>}
 */
function p118Statement(): array
{
    $coa = p118Coa('2027');
    $accounts = [];

    foreach ([
        // kode, tipe, pengaruh ke laba, atribut
        ['41000', 'revenue', '1000000.10', []],
        ['41900', 'revenue', '-50000.00', ['normal_balance' => 'debit']],
        ['41800', 'revenue', '20000.00', []],
        ['42000', 'revenue', '12500.25', ['income_statement_category' => 'investing']],
        ['51000', 'expense', '-400000.05', []],
        ['51900', 'expense', '3000.00', ['normal_balance' => 'credit']],
        ['52300', 'expense', '-30000.01', []],
        ['58000', 'expense', '-15000.00', ['income_statement_category' => 'discontinued']],
        ['59000', 'expense', '-100000.00', ['income_statement_category' => 'income_tax']],
        ['71100', 'revenue', '5000.00', []],
    ] as [$code, $type, $amount, $attributes]) {
        $accounts[$code] = p118Account($coa, $code, $type, $attributes);
        p118Post($accounts[$code], $amount);
    }

    return ['coa' => $coa, 'accounts' => $accounts];
}

test('the statement groups accounts per category and adds the mandatory subtotals', function () {
    $fixture = p118Statement();
    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    $response = getJson(P118_URL . '?presentation=psak118&fiscal_year_id=' . $fixture['coa']->fiscal_year_id)
        ->assertOk()
        ->assertJsonPath('configuration', null)
        ->assertJsonPath('computed_sections', []);
    $report = $response->json('report');

    expect(array_column($report['sections'], 'subtotal', 'category'))->toBe([
        'operating' => 'operating_profit',
        'investing' => 'profit_before_financing_and_income_tax',
        'financing' => 'profit_before_income_tax',
        'income_tax' => 'profit_from_continuing_operations',
        'discontinued' => 'net_profit',
    ])
        ->and(array_map(fn (array $rows): array => array_column($rows, 'balance', 'code'), p118Rows($report)))->toEqual([
            // Pendapatan dulu, lalu beban; akun kontra mengikuti pengaruhnya ke laba.
            'operating' => [
                '41000' => 1000000.10, '41800' => 20000, '41900' => -50000, '71100' => 5000, '51000' => -400000.05, '51900' => 3000,
            ],
            'investing' => ['42000' => 12500.25],
            'financing' => ['52300' => -30000.01],
            'income_tax' => ['59000' => -100000],
            'discontinued' => ['58000' => -15000],
        ])
        ->and($report['totals'])->toMatchArray([
            'operating' => 578000.05,
            'operating_profit' => 578000.05,
            'investing' => 12500.25,
            'profit_before_financing_and_income_tax' => 590500.3,
            'financing' => -30000.01,
            'profit_before_income_tax' => 560500.29,
            'income_tax' => -100000,
            'profit_from_continuing_operations' => 460500.29,
            'discontinued' => -15000,
            'net_profit' => 445500.29,
        ]);

    // Format standar tetap bawaan dan bentuknya tidak berubah.
    $standard = getJson(P118_URL . '?fiscal_year_id=' . $fixture['coa']->fiscal_year_id)->assertOk()->json('report');
    expect(array_keys($standard))->toBe(['revenues', 'expenses', 'totals'])
        ->and(round($standard['totals']['net_income'], 2))->toBe(445500.29);
});

test('net profit equals the standard report for every preset account and filter', function (string $industry) {
    $coa = p118Coa('2027');
    $leaves = p118PresetLeaves($coa, CoaIndustryPresetCatalog::forIndustry($industry));
    $branch = Branch::factory()->create();
    $department = Department::factory()->create();
    $amount = 1000;

    foreach ($leaves as $account) {
        // Nilai berbeda per akun, dengan sen, agar akun yang hilang selalu terlihat di selisihnya.
        $amount += 137;
        $sign = $account->normal_balance === 'debit' ? '-' : '';
        p118Post($account, "{$sign}{$amount}.13", line: ['branch_id' => $branch->id, 'department_id' => $department->id]);
        p118Post($account, "{$sign}{$amount}.29");
    }

    $filters = [
        [null, null, false],
        [$branch->id, null, false],
        [null, $department->id, false],
        [null, null, true],
    ];

    foreach ($filters as [$branchId, $departmentId, $withoutDepartment]) {
        $arguments = [$coa->fiscal_year_id, null, $branchId, $departmentId, $withoutDepartment];
        $standard = app(FinancialReportService::class)->getIncomeStatement(...$arguments);
        $psak118 = app(Psak118IncomeStatementBuilder::class)->build(...$arguments);

        expect($psak118['totals']['net_profit'])->toBe(round($standard['totals']['net_income'], 2))
            ->and($psak118['totals']['net_profit'])->not->toBe(0.0);
    }

    // Setiap akun, termasuk kelompok, muncul tepat di satu kategori.
    $codes = array_merge(...array_map(array_keys(...), array_values(p118Rows(
        app(Psak118IncomeStatementBuilder::class)->build($coa->fiscal_year_id),
    ))));
    sort($codes);
    expect($codes)->toEqual(Account::query()->where('coa_version_id', $coa->id)->orderBy('code')->pluck('code')->all())
        ->and(array_map(strval(...), $codes))->toContain('52300', '52310', '52320', '71100', '71200', '81100', '81200', '51410', '51420', '51430');

    if ($industry === 'trading') {
        expect(array_map(strval(...), $codes))->toContain('41500', '52400', '52410');
    }
})->with(CoaIndustryPresetCatalog::SUPPORTED_INDUSTRIES);

test('only lease interest leaves the operating category among the preset accounts', function () {
    $resolver = new IncomeStatementCategoryResolver;
    $coa = p118Coa('2027');
    $categories = array_map(
        $resolver->resolve(...),
        p118PresetLeaves($coa, CoaIndustryPresetCatalog::forIndustry('trading')),
    );

    expect(array_filter($categories, fn (string $category): bool => $category !== 'operating'))
        ->toEqual(['52300' => 'financing'])
        // Kode yang sama pada tipe lain bukan akun preset; nama akun tidak pernah ditebak.
        ->and($resolver->resolve(new Account(['code' => '52300', 'type' => 'revenue'])))->toBe('operating')
        ->and($resolver->resolve(new Account(['code' => '52999', 'type' => 'expense', 'name' => 'Beban Bunga Bank'])))->toBe('operating')
        ->and($resolver->resolve(new Account(['code' => '52300', 'type' => 'expense', 'income_statement_category' => 'operating'])))->toBe('operating');
});

test('the comparison year is classified with its own chart of accounts', function () {
    $previous = p118Coa('2026');
    $current = p118Coa('2027');

    p118Post(p118Account($current, '41000', 'revenue'), '1500.00');
    p118Post(p118Account($current, '52300', 'expense'), '-90.00');
    $renamed = p118Account($current, '52500', 'expense');
    p118Post($renamed, '-300.00');
    p118Post(p118Account($current, '52600', 'expense', ['income_statement_category' => 'investing']), '-40.00');

    p118Post(p118Account($previous, '41000', 'revenue'), '1000.00');
    p118Post(p118Account($previous, '52300', 'expense'), '-100.00');
    // Berganti kode lewat Pemetaan Akun.
    $old = p118Account($previous, '52000', 'expense');
    p118Post($old, '-200.00');
    AccountMapping::query()->create(['source_account_id' => $old->id, 'target_account_id' => $renamed->id, 'type' => 'rename']);
    // Kategori akun ini di COA 2026 masih bawaan (operasi).
    p118Post(p118Account($previous, '52600', 'expense'), '-50.00');
    // Hanya ada di COA 2026.
    p118Post(p118Account($previous, '59500', 'expense', ['income_statement_category' => 'discontinued']), '-25.50');

    $builder = app(Psak118IncomeStatementBuilder::class);
    $report = $builder->build($current->fiscal_year_id, $previous->fiscal_year_id);
    $rows = array_map(
        fn (array $rows): array => array_map(fn (array $row): array => [$row['balance'], $row['comparison_balance'], $row['change']], $rows),
        p118Rows($report),
    );

    expect($rows)->toEqual([
        'operating' => [
            '41000' => [1500.0, 1000.0, 500.0],
            '52500' => [-300.0, -200.0, -100.0],
            '52600' => [0.0, -50.0, 50.0],
        ],
        'investing' => ['52600' => [-40.0, 0.0, -40.0]],
        'financing' => ['52300' => [-90.0, -100.0, 10.0]],
        'income_tax' => [],
        'discontinued' => ['59500' => [0.0, -25.5, 25.5]],
    ])
        ->and($report['totals'])->toMatchArray([
            'operating_profit' => 1200.0,
            'comparison_operating_profit' => 750.0,
            'change_operating_profit' => 450.0,
            'change_percentage_operating_profit' => 60.0,
            'comparison_profit_before_financing_and_income_tax' => 750.0,
            'comparison_financing' => -100.0,
            // Beban bunga turun 10%: perubahan positif terhadap laba.
            'change_percentage_financing' => 10.0,
            'net_profit' => 1070.0,
            'comparison_net_profit' => 624.5,
            'change_net_profit' => 445.5,
        ])
        // Kolom pembanding sama dengan laporan tahun 2026 yang dibuka sendiri, di kedua format.
        ->and($builder->build($previous->fiscal_year_id)['totals'])->toMatchArray(['operating_profit' => 750.0, 'net_profit' => 624.5])
        ->and(app(FinancialReportService::class)->getIncomeStatement($previous->fiscal_year_id)['totals']['net_income'])->toBe(624.5);
});

test('changing the category of an account moves it to another subtotal', function () {
    ['coa' => $coa, 'accounts' => $accounts] = p118Statement();
    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report', 'account', 'account.edit']), ['*']);

    putJson("/api/accounts/{$accounts['71100']->ulid}", [
        ...$accounts['71100']->only(['coa_version_id', 'code', 'name', 'type', 'normal_balance', 'level']),
        'income_statement_category' => 'financing',
    ])->assertOk()->assertJsonPath('data.income_statement_category', 'financing');

    $report = getJson(P118_URL . "?presentation=psak118&fiscal_year_id={$coa->fiscal_year_id}")->assertOk()->json('report');

    expect(array_map(strval(...), array_keys(p118Rows($report)['financing'])))->toBe(['71100', '52300'])
        ->and($report['totals'])->toMatchArray([
            'operating_profit' => 573000.05,
            'financing' => -25000.01,
            'net_profit' => 445500.29,
        ]);
});

test('the statement needs the report permission and stays inside the active company', function () {
    ['coa' => $coa, 'accounts' => $accounts] = p118Statement();
    $other = Company::factory()->create();
    p118Post($accounts['41000'], '777.00', ['company_id' => $other->id]);
    $url = P118_URL . "?presentation=psak118&fiscal_year_id={$coa->fiscal_year_id}";

    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
    getJson($url)->assertForbidden();
    postJson(P118_URL . '/export', ['fiscal_year_id' => $coa->fiscal_year_id, 'presentation' => 'psak118'])->assertForbidden();

    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);
    expect(getJson($url)->assertOk()->json('report.totals.net_profit'))->toBe(445500.29);
    getJson($url, ['X-Company-Id' => (string) $other->id])->assertForbidden();

    Sanctum::actingAs(createCompanyUser($other, ['income_statement_report']), ['*']);
    expect(getJson($url)->assertOk()->json('report.totals.net_profit'))->toEqual(777);
});

test('an unknown presentation is rejected', function () {
    $fiscalYearId = p118Coa('2027')->fiscal_year_id;
    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    getJson(P118_URL . "?presentation=ifrs&fiscal_year_id={$fiscalYearId}")->assertUnprocessable()->assertJsonValidationErrors('presentation');
    postJson(P118_URL . '/export', ['fiscal_year_id' => $fiscalYearId, 'presentation' => 'ifrs'])
        ->assertUnprocessable()->assertJsonValidationErrors('presentation');
});

test('the export follows the chosen presentation', function () {
    Storage::fake('public');
    ['coa' => $coa] = p118Statement();
    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    $export = function (array $payload) use ($coa): array {
        $filename = postJson(P118_URL . '/export', ['fiscal_year_id' => $coa->fiscal_year_id, ...$payload], ['X-Locale' => 'id'])
            ->assertOk()->json('filename');

        // Kolom: bagian, kode, nama, nilai.
        return array_map(
            fn (array $row): array => [$row[0], (string) $row[1], trim((string) $row[2]), $row[4]],
            array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1),
        );
    };

    expect($export(['presentation' => 'psak118']))->toEqual([
        ['Operasi', '41000', 'Akun 41000', 1000000.10],
        ['Operasi', '41800', 'Akun 41800', 20000],
        ['Operasi', '41900', 'Akun 41900', -50000],
        ['Operasi', '71100', 'Akun 71100', 5000],
        ['Operasi', '51000', 'Akun 51000', -400000.05],
        ['Operasi', '51900', 'Akun 51900', 3000],
        ['Operasi', '', 'Total Operasi', 578000.05],
        ['Laba Operasi', '', 'Laba Operasi', 578000.05],
        ['Investasi', '42000', 'Akun 42000', 12500.25],
        ['Investasi', '', 'Total Investasi', 12500.25],
        ['Laba Sebelum Pendanaan dan Pajak Penghasilan', '', 'Laba Sebelum Pendanaan dan Pajak Penghasilan', 590500.3],
        ['Pendanaan', '52300', 'Akun 52300', -30000.01],
        ['Pendanaan', '', 'Total Pendanaan', -30000.01],
        ['Laba Sebelum Pajak Penghasilan', '', 'Laba Sebelum Pajak Penghasilan', 560500.29],
        ['Pajak Penghasilan', '59000', 'Akun 59000', -100000],
        ['Pajak Penghasilan', '', 'Total Pajak Penghasilan', -100000],
        ['Laba dari Operasi yang Dilanjutkan', '', 'Laba dari Operasi yang Dilanjutkan', 460500.29],
        ['Operasi yang Dihentikan', '58000', 'Akun 58000', -15000],
        ['Operasi yang Dihentikan', '', 'Total Operasi yang Dihentikan', -15000],
        ['Laba Bersih', '', 'Laba Bersih', 445500.29],
    ])
        ->and(array_column($export([]), 2))->toContain('Total Revenues', 'Net Income')->not->toContain('Laba Operasi');
});
