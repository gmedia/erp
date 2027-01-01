<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\ManagementPerformanceMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';
require_once __DIR__ . '/../../Support/FinancialReportPdfFixtures.php';

uses(RefreshDatabase::class)->group('reports', 'psak118-mpm');

const MPM_API_URL = '/api/management-performance-measures';
const MPM_REPORT_URL = '/api/reports/income-statement';

/**
 * @return array{company: Company, year: FiscalYear, coa: CoaVersion, accounts: array<string, Account>}
 */
function mpmFixture(string $year = '2027', ?Company $company = null): array
{
    $company ??= docPdfDefaultCompany();
    $fiscalYear = FiscalYear::factory()->create([
        'name' => $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = [];

    foreach ([
        ['41000', 'Operating Revenue', 'revenue', 'credit', null],
        ['41800', 'One-off Disposal Gain', 'revenue', 'credit', null],
        ['42000', 'Investment Income', 'revenue', 'credit', 'investing'],
        ['51000', 'Operating Expense', 'expense', 'debit', null],
        ['51500', 'Restructuring Expense', 'expense', 'debit', null],
        ['52300', 'Lease Interest Expense', 'expense', 'debit', null],
        ['59000', 'Income Tax Expense', 'expense', 'debit', 'income_tax'],
        ['11100', 'Cash', 'asset', 'debit', null],
    ] as [$code, $name, $type, $normal, $category]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normal,
            'income_statement_category' => $category,
            'is_active' => true,
        ]);
    }

    return [
        'company' => $company,
        'year' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
    ];
}

function mpmPost(Account $account, string $profitEffect, ?Company $company = null): void
{
    $isCredit = bccomp($profitEffect, '0', 2) >= 0;
    $value = ltrim($profitEffect, '-');
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $account->coaVersion->fiscal_year_id,
        'company_id' => $company?->id,
        'status' => 'posted',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $account->id,
        'debit' => $isCredit ? '0.00' : $value,
        'credit' => $isCredit ? $value : '0.00',
    ]);
}

test('empty MPM leaves standard income statement, PSAK 118 numbers, and PDF untouched', function () {
    $fixture = mpmFixture('2027');
    mpmPost($fixture['accounts']['41000'], '1000000.10', $fixture['company']);
    mpmPost($fixture['accounts']['51000'], '-400000.05', $fixture['company']);
    mpmPost($fixture['accounts']['42000'], '25000.25', $fixture['company']);
    mpmPost($fixture['accounts']['52300'], '-10000.01', $fixture['company']);
    mpmPost($fixture['accounts']['59000'], '-50000.00', $fixture['company']);

    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    $standard = getJson(MPM_REPORT_URL . '?fiscal_year_id=' . $fixture['year']->id)->assertOk()->json();
    expect($standard)->not->toHaveKey('management_performance_measures')
        ->and(round($standard['report']['totals']['net_income'], 2))->toBe(565000.29);

    $psak118 = getJson(MPM_REPORT_URL . '?presentation=psak118&fiscal_year_id=' . $fixture['year']->id)
        ->assertOk()
        ->assertJsonPath('management_performance_measures', [])
        ->json('report');

    expect($psak118['totals'])->toMatchArray([
        'operating_profit' => 600000.05,
        'profit_before_financing_and_income_tax' => 625000.3,
        'net_profit' => 565000.29,
    ]);

    $pdfText = finPdfText('income-statement', [
        'fiscal_year_id' => $fixture['year']->id,
        'presentation' => 'psak118',
    ], 'en');

    expect($pdfText)->toContain('Operating Profit 600.000,05', 'Net Profit 565.000,29')
        ->not->toContain('Management-Defined Performance Measures');
});

test('add and subtract adjustments reconcile accurately with BCMath across subtotals and comparison year', function () {
    $current = mpmFixture('2027');
    $previous = mpmFixture('2026', $current['company']);

    // 2027: operating = 1000.10 + 20.05 - 300.03 - 100.01 = 620.11
    //       investing = +50.02 -> pbfit = 670.13
    //       financing = -15.04, tax = -120.00 -> net_profit = 535.09
    mpmPost($current['accounts']['41000'], '1000.10', $current['company']);
    mpmPost($current['accounts']['41800'], '20.05', $current['company']);
    mpmPost($current['accounts']['51000'], '-300.03', $current['company']);
    mpmPost($current['accounts']['51500'], '-100.01', $current['company']);
    mpmPost($current['accounts']['42000'], '50.02', $current['company']);
    mpmPost($current['accounts']['52300'], '-15.04', $current['company']);
    mpmPost($current['accounts']['59000'], '-120.00', $current['company']);

    // 2026: operating = 500.00 + 10.00 - 200.00 - 40.00 = 270.00
    //       investing = +30.00 -> pbfit = 300.00
    mpmPost($previous['accounts']['41000'], '500.00', $current['company']);
    mpmPost($previous['accounts']['41800'], '10.00', $current['company']);
    mpmPost($previous['accounts']['51000'], '-200.00', $current['company']);
    mpmPost($previous['accounts']['51500'], '-40.00', $current['company']);
    mpmPost($previous['accounts']['42000'], '30.00', $current['company']);

    // Exclude restructuring (-100.01 -> +100.01), exclude disposal gain (+20.05 -> -20.05), add investment income (+50.02)
    // Total adjustment = 100.01 - 20.05 + 50.02 = 129.98
    // MPM = 620.11 + 129.98 = 750.09
    // Comparison adjustment = 40.00 - 10.00 + 30.00 = 60.00
    // Comparison MPM = 270.00 + 60.00 = 330.00
    $measure = ManagementPerformanceMeasure::factory()->create([
        'company_id' => $current['company']->id,
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit',
        'base_subtotal' => ManagementPerformanceMeasure::BASE_OPERATING_PROFIT,
        'sort_order' => 1,
        'adjustments' => [
            [
                'label' => 'Exclude restructuring expense',
                'sign' => ManagementPerformanceMeasure::SIGN_SUBTRACT,
                'account_codes' => ['51500'],
            ],
            [
                'label' => 'Exclude disposal gain',
                'sign' => ManagementPerformanceMeasure::SIGN_SUBTRACT,
                'account_codes' => ['41800'],
            ],
            [
                'label' => 'Include investment income',
                'sign' => ManagementPerformanceMeasure::SIGN_ADD,
                'account_codes' => ['42000'],
            ],
        ],
    ]);

    // Inactive measure must never appear
    ManagementPerformanceMeasure::factory()->inactive()->create([
        'company_id' => $current['company']->id,
        'code' => 'HIDDEN_MPM',
        'name' => 'Hidden Inactive Measure',
    ]);

    // Net profit measure adding back tax (-120.00 -> +120.00) => 535.09 + 120.00 = 655.09
    ManagementPerformanceMeasure::factory()->create([
        'company_id' => $current['company']->id,
        'code' => 'PRE_TAX_MPM',
        'name' => 'Pre-Tax Adjusted Profit',
        'base_subtotal' => ManagementPerformanceMeasure::BASE_NET_PROFIT,
        'sort_order' => 2,
        'adjustments' => [
            [
                'label' => 'Exclude income tax',
                'sign' => ManagementPerformanceMeasure::SIGN_SUBTRACT,
                'account_codes' => ['59000'],
            ],
        ],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    $response = getJson(
        MPM_REPORT_URL . "?presentation=psak118&fiscal_year_id={$current['year']->id}&comparison_year_id={$previous['year']->id}"
    )->assertOk();

    $mpms = $response->json('management_performance_measures');
    expect($mpms)->toHaveCount(2);

    expect($mpms[0])->toMatchArray([
        'ulid' => $measure->ulid,
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit',
        'base_subtotal' => 'operating_profit',
        'base_amount' => '620.11',
        'comparison_base_amount' => '270.00',
        'change_base_amount' => '350.11',
        'adjustments_total' => '129.98',
        'comparison_adjustments_total' => '60.00',
        'change_adjustments_total' => '69.98',
        'mpm_amount' => '750.09',
        'comparison_mpm_amount' => '330.00',
        'change_mpm_amount' => '420.09',
    ]);

    // Verify exact BCMath invariant: base + sum(signed) === mpm
    $sumSigned = array_reduce(
        $mpms[0]['adjustments'],
        static fn (string $carry, array $item): string => bcadd($carry, $item['signed_amount'], 2),
        '0.00',
    );
    expect(bcadd($mpms[0]['base_amount'], $sumSigned, 2))->toBe($mpms[0]['mpm_amount'])
        ->and($mpms[0]['adjustments'][0]['raw_amount'])->toBe('-100.01')
        ->and($mpms[0]['adjustments'][0]['signed_amount'])->toBe('100.01')
        ->and($mpms[0]['adjustments'][1]['raw_amount'])->toBe('20.05')
        ->and($mpms[0]['adjustments'][1]['signed_amount'])->toBe('-20.05')
        ->and($mpms[0]['adjustments'][2]['raw_amount'])->toBe('50.02')
        ->and($mpms[0]['adjustments'][2]['signed_amount'])->toBe('50.02');

    expect($mpms[1])->toMatchArray([
        'code' => 'PRE_TAX_MPM',
        'base_subtotal' => 'net_profit',
        'base_amount' => '535.09',
        'adjustments_total' => '120.00',
        'mpm_amount' => '655.09',
    ]);
});

test('PDF export renders the MPM reconciliation section in EN and ID', function () {
    $fixture = mpmFixture('2027');
    mpmPost($fixture['accounts']['41000'], '100000.00', $fixture['company']);
    mpmPost($fixture['accounts']['51500'], '-25000.50', $fixture['company']);

    ManagementPerformanceMeasure::factory()->create([
        'company_id' => $fixture['company']->id,
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit',
        'base_subtotal' => ManagementPerformanceMeasure::BASE_OPERATING_PROFIT,
        'adjustments' => [
            [
                'label' => 'Restructuring add-back',
                'sign' => ManagementPerformanceMeasure::SIGN_SUBTRACT,
                'account_codes' => ['51500'],
            ],
        ],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['income_statement_report']), ['*']);

    $enText = finPdfText('income-statement', [
        'fiscal_year_id' => $fixture['year']->id,
        'presentation' => 'psak118',
    ], 'en');

    expect($enText)->toContain(
        'Management-Defined Performance Measures (MPM)',
        'ADJ_OP Adjusted Operating Profit',
        'Operating Profit 74.999,50',
        '- Restructuring add-back 25.000,50',
        'Total Adjustments 25.000,50',
        'ADJ_OP Adjusted Operating Profit 100.000',
    );

    $idText = finPdfText('income-statement', [
        'fiscal_year_id' => $fixture['year']->id,
        'presentation' => 'psak118',
    ], 'id');

    expect($idText)->toContain(
        'Ukuran Kinerja Tetapan Manajemen (UKTM / MPM)',
        'Total Penyesuaian 25.000,50',
    );
});

test('MPM CRUD enforces permissions, ULID route keys, validation, and cross-company isolation', function () {
    $fixtureA = mpmFixture('2027');
    $companyA = $fixtureA['company'];
    $companyB = Company::factory()->create(['name' => 'Company B']);

    mpmPost($fixtureA['accounts']['41000'], '1000.00', $companyA);
    mpmPost($fixtureA['accounts']['51500'], '-200.00', $companyA);
    mpmPost($fixtureA['accounts']['41000'], '500.00', $companyB);
    mpmPost($fixtureA['accounts']['51500'], '-50.00', $companyB);

    // Without MPM permission
    Sanctum::actingAs(createCompanyUser($companyA, ['income_statement_report']), ['*']);
    getJson(MPM_API_URL)->assertForbidden();
    postJson(MPM_API_URL, [])->assertForbidden();

    // With full MPM permissions on company A
    Sanctum::actingAs(createCompanyUser($companyA, [
        'income_statement_report',
        'management_performance_measure',
        'management_performance_measure.create',
        'management_performance_measure.edit',
        'management_performance_measure.delete',
    ]), ['*']);

    // Accounts helper works without `account` permission and excludes balance sheet accounts
    $accountCodes = collect(getJson(MPM_API_URL . '/accounts?fiscal_year_id=' . $fixtureA['year']->id)
        ->assertOk()
        ->json('data'))
        ->pluck('code')
        ->all();
    expect($accountCodes)->toContain('41000', '51500')->not->toContain('11100');

    // Validation rejects balance sheet code, unknown code, and invalid base_subtotal
    postJson(MPM_API_URL, [
        'code' => 'BAD_MPM',
        'name' => 'Bad Measure',
        'base_subtotal' => 'unknown_subtotal',
        'adjustments' => [
            ['label' => 'Invalid accounts', 'sign' => 'add', 'account_codes' => ['11100', '99999']],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['base_subtotal', 'adjustments.0.account_codes']);

    // Create valid MPM for company A
    $created = postJson(MPM_API_URL, [
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit A',
        'description' => 'Company A measure',
        'base_subtotal' => 'operating_profit',
        'sort_order' => 5,
        'adjustments' => [
            ['label' => 'Exclude restructuring', 'sign' => 'subtract', 'account_codes' => ['51500']],
        ],
    ])->assertCreated()->json('data');

    expect($created['company_id'])->toBe($companyA->id)
        ->and($created['ulid'])->not->toBeEmpty();

    // Duplicate code within same company rejected
    postJson(MPM_API_URL, [
        'code' => 'ADJ_OP',
        'name' => 'Duplicate Code',
        'base_subtotal' => 'operating_profit',
        'adjustments' => [
            ['label' => 'Exclude restructuring', 'sign' => 'subtract', 'account_codes' => ['51500']],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['code']);

    // Numeric ID route binding is rejected (ULID-only)
    getJson(MPM_API_URL . "/{$created['id']}")->assertNotFound();

    // Update via ULID succeeds
    putJson(MPM_API_URL . "/{$created['ulid']}", [
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit A v2',
        'base_subtotal' => 'operating_profit',
        'is_active' => true,
        'sort_order' => 1,
        'adjustments' => [
            ['label' => 'Exclude restructuring', 'sign' => 'subtract', 'account_codes' => ['51500']],
        ],
    ])->assertOk()->assertJsonPath('data.name', 'Adjusted Operating Profit A v2');

    // Switch to Company B user
    Sanctum::actingAs(createCompanyUser($companyB, [
        'income_statement_report',
        'management_performance_measure',
        'management_performance_measure.create',
        'management_performance_measure.edit',
        'management_performance_measure.delete',
    ]), ['*']);

    // Company B cannot see or mutate Company A's MPM
    getJson(MPM_API_URL)->assertOk()->assertJsonCount(0, 'data');
    getJson(MPM_API_URL . "/{$created['ulid']}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson(MPM_API_URL . "/{$created['ulid']}", [
        'code' => 'ADJ_OP',
        'name' => 'Hijack',
        'base_subtotal' => 'operating_profit',
        'adjustments' => [['label' => 'x', 'sign' => 'add', 'account_codes' => ['51500']]],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    deleteJson(MPM_API_URL . "/{$created['ulid']}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    // Company B report & PDF exclude Company A's MPM
    getJson(MPM_REPORT_URL . "?presentation=psak118&fiscal_year_id={$fixtureA['year']->id}")
        ->assertOk()
        ->assertJsonPath('management_performance_measures', []);

    // Company B can reuse the same code `ADJ_OP` independently and only aggregates Company B journals (500 - 50 + 50 = 500)
    $createdB = postJson(MPM_API_URL, [
        'code' => 'ADJ_OP',
        'name' => 'Adjusted Operating Profit B',
        'base_subtotal' => 'operating_profit',
        'adjustments' => [
            ['label' => 'Exclude restructuring B', 'sign' => 'subtract', 'account_codes' => ['51500']],
        ],
    ])->assertCreated()->json('data');

    $reportB = getJson(MPM_REPORT_URL . "?presentation=psak118&fiscal_year_id={$fixtureA['year']->id}")
        ->assertOk()
        ->json('management_performance_measures');

    expect($reportB)->toHaveCount(1)
        ->and($reportB[0]['ulid'])->toBe($createdB['ulid'])
        ->and($reportB[0]['base_amount'])->toBe('450.00')
        ->and($reportB[0]['adjustments'][0]['signed_amount'])->toBe('50.00')
        ->and($reportB[0]['mpm_amount'])->toBe('500.00');

    // Delete Company B's MPM works
    deleteJson(MPM_API_URL . "/{$createdB['ulid']}")->assertNoContent();
});
