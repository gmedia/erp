<?php

use App\Actions\FinancialDashboard\GetFinancialDashboardDataAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\FinancialReportService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesTestUserWithPermissions;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class, CreatesTestUserWithPermissions::class)->group('financial-dashboard');

describe('Financial Dashboard API', function () {
    beforeEach(function () {
        Sanctum::actingAs($this->createTestUserWithPermissions(['financial_dashboard']), ['*']);
    });

    test('returns correct JSON structure', function () {
        FiscalYear::factory()->create(['status' => 'open']);

        $response = getJson('/api/financial-dashboard');

        $response->assertOk()
            ->assertJsonStructure([
                'fiscal_years',
                'selected_year_id',
                'comparison_year_id',
                'selected_branch_id',
                'kpis' => [
                    'revenue' => ['value', 'change', 'comparison_value', 'scope'],
                    'expenses' => ['value', 'change', 'comparison_value', 'scope'],
                    'net_income' => ['value', 'change', 'comparison_value', 'scope'],
                    'total_assets' => ['value', 'change', 'comparison_value', 'scope'],
                    'total_liabilities' => ['value', 'change', 'comparison_value', 'scope'],
                    'equity' => ['value', 'change', 'comparison_value', 'scope'],
                    'cash_balance' => ['value', 'change', 'comparison_value', 'scope'],
                ],
                'cash_flow_summary' => ['inflow', 'outflow', 'net'],
                'expense_breakdown',
                'monthly_trends',
                'branch_scope' => ['branch_id', 'segment_scope', 'excludes_unallocated'],
            ]);
    });

    test('returns empty KPIs when no fiscal year exists', function () {
        $response = getJson('/api/financial-dashboard');

        $response->assertOk()
            ->assertJsonPath('selected_year_id', null);
    });

    test('selects preferred fiscal year by default', function () {
        $oldYear = FiscalYear::factory()->create([
            'status' => 'closed',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $currentYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);

        $response = getJson('/api/financial-dashboard');

        $response->assertOk()
            ->assertJsonPath('selected_year_id', $currentYear->id);
    });

    test('accepts fiscal_year_id query parameter', function () {
        $year = FiscalYear::factory()->create(['status' => 'open']);

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$year->id}");

        $response->assertOk()
            ->assertJsonPath('selected_year_id', $year->id);
    });

    test('calculates KPIs from posted journal entries', function () {
        $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $revenueAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $expenseAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $journalEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
        ]);

        JournalEntryLine::factory()->create([
            'journal_entry_id' => $journalEntry->id,
            'account_id' => $revenueAccount->id,
            'debit' => 0,
            'credit' => 500000,
        ]);

        JournalEntryLine::factory()->create([
            'journal_entry_id' => $journalEntry->id,
            'account_id' => $expenseAccount->id,
            'debit' => 300000,
            'credit' => 0,
        ]);

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");

        $response->assertOk();

        $kpis = $response->json('kpis');
        expect((float) $kpis['revenue']['value'])->toBe(500000.0)
            ->and((float) $kpis['expenses']['value'])->toBe(300000.0)
            ->and((float) $kpis['net_income']['value'])->toBe(200000.0);
    });

    test('returns monthly trends bucketed by entry_date across multiple months without MariaDB MONTH()', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $revenueAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $expenseAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $entries = [
            ['date' => '2024-01-15', 'revenue' => 100000.0, 'expense' => 30000.0],
            ['date' => '2024-03-10', 'revenue' => 250000.0, 'expense' => 75000.0],
            ['date' => '2024-03-25', 'revenue' => 50000.0, 'expense' => 25000.0],
            ['date' => '2024-07-01', 'revenue' => 0.0, 'expense' => 200000.0],
        ];

        foreach ($entries as $entry) {
            $journal = JournalEntry::factory()->create([
                'fiscal_year_id' => $fiscalYear->id,
                'status' => 'posted',
                'entry_date' => $entry['date'],
            ]);

            JournalEntryLine::factory()->create([
                'journal_entry_id' => $journal->id,
                'account_id' => $revenueAccount->id,
                'debit' => 0,
                'credit' => $entry['revenue'],
            ]);

            JournalEntryLine::factory()->create([
                'journal_entry_id' => $journal->id,
                'account_id' => $expenseAccount->id,
                'debit' => $entry['expense'],
                'credit' => 0,
            ]);
        }

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");
        $response->assertOk();

        $trends = $response->json('monthly_trends');
        $byMonth = collect($trends)->keyBy('month');

        expect($trends)->toHaveCount(12);
        expect((float) $byMonth[1]['revenue'])->toBe(100000.0);
        expect((float) $byMonth[1]['expenses'])->toBe(30000.0);
        expect((float) $byMonth[3]['revenue'])->toBe(300000.0);
        expect((float) $byMonth[3]['expenses'])->toBe(100000.0);
        expect((float) $byMonth[7]['revenue'])->toBe(0.0);
        expect((float) $byMonth[7]['expenses'])->toBe(200000.0);
        expect((float) $byMonth[2]['revenue'])->toBe(0.0);
        expect((float) $byMonth[2]['expenses'])->toBe(0.0);
        expect($byMonth[3]['label'])->toBe('Mar');
    });

    test('keeps a negative revenue month negative in monthly trends (V8-17)', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $revenueAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);
        $expenseAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $november = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => '2024-11-10',
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $november->id,
            'account_id' => $revenueAccount->id,
            'debit' => 2000000,
            'credit' => 0,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $november->id,
            'account_id' => $expenseAccount->id,
            'debit' => 1300000,
            'credit' => 0,
        ]);

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");
        $response->assertOk();

        $november = collect($response->json('monthly_trends'))->firstWhere('month', 11);

        expect((float) $november['revenue'])->toBe(-2000000.0)
            ->and((float) $november['expenses'])->toBe(1300000.0)
            ->and((float) $november['net_income'])->toBe(-3300000.0);
    });

    test('requires authentication', function () {
        // Reset auth
        app('auth')->forgetGuards();

        $response = getJson('/api/financial-dashboard');

        $response->assertUnauthorized();
    });

    test('requires financial_dashboard permission', function () {
        Sanctum::actingAs($this->createTestUserWithPermissions([]), ['*']);

        $response = getJson('/api/financial-dashboard');

        $response->assertForbidden();
    });

    test('returns monthly trends with correct structure', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $revenueAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $journalEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => '2024-03-15',
        ]);

        JournalEntryLine::factory()->create([
            'journal_entry_id' => $journalEntry->id,
            'account_id' => $revenueAccount->id,
            'debit' => 0,
            'credit' => 100000,
        ]);

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");

        $response->assertOk();
        $trends = $response->json('monthly_trends');

        expect($trends)->toHaveCount(12)
            ->and($trends[2]['month'])->toBe(3)
            ->and($trends[2]['label'])->toBe('Mar')
            ->and((float) $trends[2]['revenue'])->toBe(100000.0)
            ->and((float) $trends[2]['expenses'])->toBe(0.0)
            ->and((float) $trends[2]['net_income'])->toBe(100000.0);
    });

    test('branch filter scopes P&L to the branch and excludes null-branch entries', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $revenueAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $branchEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'branch_id' => $branch->id,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $branchEntry->id,
            'account_id' => $revenueAccount->id,
            'branch_id' => $branch->id,
            'debit' => 0,
            'credit' => 400000,
        ]);

        $companyWideEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'branch_id' => null,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $companyWideEntry->id,
            'account_id' => $revenueAccount->id,
            'branch_id' => null,
            'debit' => 0,
            'credit' => 600000,
        ]);

        $unscoped = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");
        $unscoped->assertOk();
        expect((float) $unscoped->json('kpis.revenue.value'))->toBe(1000000.0)
            ->and($unscoped->json('kpis.revenue.scope'))->toBe('company')
            ->and($unscoped->json('selected_branch_id'))->toBeNull()
            ->and($unscoped->json('branch_scope.excludes_unallocated'))->toBeFalse();

        $scoped = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}&branch_id={$branch->id}");
        $scoped->assertOk();
        expect((float) $scoped->json('kpis.revenue.value'))->toBe(400000.0)
            ->and($scoped->json('kpis.revenue.scope'))->toBe('branch')
            ->and($scoped->json('selected_branch_id'))->toBe($branch->id)
            ->and($scoped->json('branch_scope.excludes_unallocated'))->toBeTrue();
    });

    test('balance sheet KPIs stay company-wide and unchanged under a branch filter', function () {
        $branch = Branch::factory()->create();
        $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $assetAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);
        $equityAccount = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'equity',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $companyWideEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'branch_id' => null,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $companyWideEntry->id,
            'account_id' => $assetAccount->id,
            'debit' => 800000,
            'credit' => 0,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $companyWideEntry->id,
            'account_id' => $equityAccount->id,
            'debit' => 0,
            'credit' => 800000,
        ]);

        $unscoped = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");
        $scoped = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}&branch_id={$branch->id}");

        $unscoped->assertOk();
        $scoped->assertOk();

        expect((float) $scoped->json('kpis.total_assets.value'))
            ->toBe((float) $unscoped->json('kpis.total_assets.value'))
            ->and((float) $scoped->json('kpis.total_assets.value'))->toBe(800000.0)
            ->and($scoped->json('kpis.total_assets.scope'))->toBe('company')
            ->and($scoped->json('kpis.equity.scope'))->toBe('company')
            ->and((float) $scoped->json('cash_flow_summary.net'))
            ->toBe((float) $unscoped->json('cash_flow_summary.net'));
    });

    test('expense breakdown lists top expense accounts with others instead of one root bar', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);

        $cash = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'code' => '11110',
            'name' => 'Cash in Bank',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $expenseRoot = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'code' => '50000',
            'name' => 'Expenses',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $expenseNames = ['Salaries', 'Rent', 'Utilities', 'Marketing', 'Depreciation', 'Office Supplies'];
        $expenseAmounts = [600000, 500000, 400000, 300000, 200000, 100000];

        foreach ($expenseNames as $index => $name) {
            $account = Account::factory()->create([
                'coa_version_id' => $coaVersion->id,
                'code' => (string) (51000 + $index),
                'name' => $name,
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'parent_id' => $expenseRoot->id,
            ]);

            $entry = JournalEntry::factory()->create([
                'fiscal_year_id' => $fiscalYear->id,
                'status' => 'posted',
                'entry_date' => '2024-06-01',
            ]);

            JournalEntryLine::factory()->create([
                'journal_entry_id' => $entry->id,
                'account_id' => $account->id,
                'debit' => $expenseAmounts[$index],
                'credit' => 0,
            ]);
            JournalEntryLine::factory()->create([
                'journal_entry_id' => $entry->id,
                'account_id' => $cash->id,
                'debit' => 0,
                'credit' => $expenseAmounts[$index],
            ]);
        }

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");
        $response->assertOk();

        $breakdown = $response->json('expense_breakdown');
        $values = array_map(static fn (array $item): float => (float) $item['value'], $breakdown);

        expect($breakdown)->toHaveCount(6)
            ->and(array_column($breakdown, 'name'))->toBe([
                'Salaries',
                'Rent',
                'Utilities',
                'Marketing',
                'Depreciation',
                'Others',
            ])
            ->and($values)->toBe([600000.0, 500000.0, 400000.0, 300000.0, 200000.0, 100000.0]);
    });

    test('cash balance includes opening balance while net cash flow excludes opening entries', function () {
        $priorYear = FiscalYear::factory()->create([
            'name' => '2024',
            'start_date' => '2024-01-01',
            'end_date' => '2024-12-31',
            'status' => 'closed',
        ]);
        $fiscalYear = FiscalYear::factory()->create([
            'name' => '2025',
            'start_date' => '2025-01-01',
            'end_date' => '2025-12-31',
            'status' => 'open',
        ]);
        $coaVersion = CoaVersion::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);
        $cash = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'is_cash_flow' => true,
            'level' => 1,
            'parent_id' => null,
        ]);
        $equity = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'equity',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);
        $revenue = Account::factory()->create([
            'coa_version_id' => $coaVersion->id,
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 1,
            'parent_id' => null,
        ]);

        $priorCash = JournalEntry::factory()->create([
            'fiscal_year_id' => $priorYear->id,
            'status' => 'posted',
            'entry_date' => '2024-12-31',
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $priorCash->id,
            'account_id' => $cash->id,
            'debit' => 1000000,
            'credit' => 0,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $priorCash->id,
            'account_id' => $equity->id,
            'debit' => 0,
            'credit' => 1000000,
        ]);

        // Saldo awal dipindahkan ke COA aktif: bukan arus kas tahun berjalan.
        $opening = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => '2025-01-01',
            'reference' => 'OPENING-FY-' . $fiscalYear->id,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $opening->id,
            'account_id' => $cash->id,
            'debit' => 1000000,
            'credit' => 0,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $opening->id,
            'account_id' => $equity->id,
            'debit' => 0,
            'credit' => 1000000,
        ]);

        $flow = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => '2025-03-10',
            'reference' => 'RCV-202503-0001',
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $flow->id,
            'account_id' => $cash->id,
            'debit' => 200000,
            'credit' => 0,
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $flow->id,
            'account_id' => $revenue->id,
            'debit' => 0,
            'credit' => 200000,
        ]);

        $response = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}");

        $response->assertOk();
        expect((float) $response->json('kpis.cash_balance.value'))->toBe(1200000.0)
            ->and((float) $response->json('cash_flow_summary.inflow'))->toBe(200000.0)
            ->and((float) $response->json('cash_flow_summary.outflow'))->toBe(0.0)
            ->and((float) $response->json('cash_flow_summary.net'))->toBe(200000.0);
    });
});

test('monthly trends SQL aggregation matches legacy month bucketing for July fiscal year scopes and negative months', function () {
    $service = app(FinancialReportService::class);
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyId = (int) $company->id;
    $otherCompany = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $companyId]);

    $fy = FiscalYear::factory()->create([
        'name' => 'FY-Jul-2025',
        'start_date' => '2025-07-01',
        'end_date' => '2026-06-30',
        'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $fy->id, 'status' => 'active']);
    $otherCoa = CoaVersion::factory()->create(['status' => 'active']);

    $revA = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'revenue', 'normal_balance' => 'credit']);
    $revB = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'revenue', 'normal_balance' => 'credit']);
    $expA = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'expense', 'normal_balance' => 'debit']);
    $expB = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'expense', 'normal_balance' => 'debit']);
    $otherRev = Account::factory()->create(['coa_version_id' => $otherCoa->id, 'type' => 'revenue', 'normal_balance' => 'credit']);
    $cash = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'is_cash_flow' => true]);

    // Bulan-bulan dalam FY lintas tahun kalender (Jul 2025 .. Jun 2026), termasuk bulan kosong (Mei = 5).
    $sampleDates = [
        '2025-07-05', '2025-07-22', '2025-08-10', '2025-09-15', '2025-10-03', '2025-11-19',
        '2025-12-28', '2026-01-07', '2026-01-25', '2026-02-14', '2026-03-03', '2026-04-17', '2026-06-29',
    ];
    foreach ($sampleDates as $i => $date) {
        $entry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fy->id,
            'status' => 'posted',
            'entry_date' => $date,
            'company_id' => $companyId,
            'book_code' => $i % 5 === 0 ? 'IFRS' : 'STATUTORY',
        ]);
        $revAmt = 1000.25 * ($i + 1);
        $expAmt = 400.75 * ($i + 2);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $revA->id, 'debit' => 0, 'credit' => $revAmt, 'branch_id' => $branch->id]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $revB->id, 'debit' => $revAmt / 4, 'credit' => 0, 'branch_id' => null]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $expA->id, 'debit' => $expAmt, 'credit' => 0, 'branch_id' => $branch->id]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $expB->id, 'debit' => 0, 'credit' => 125.25, 'branch_id' => null]);
        // Baris non P&L dan COA lain harus diabaikan.
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $cash->id, 'debit' => 500, 'credit' => 0, 'branch_id' => $branch->id]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $otherRev->id, 'debit' => 0, 'credit' => 9999, 'branch_id' => $branch->id]);

        if ($i === 2) {
            // Revenue negatif (debit melebihi kredit) dan expense kredit.
            $neg = JournalEntry::factory()->create(['fiscal_year_id' => $fy->id, 'status' => 'posted', 'entry_date' => '2025-08-12', 'company_id' => $companyId, 'book_code' => 'STATUTORY']);
            JournalEntryLine::factory()->create(['journal_entry_id' => $neg->id, 'account_id' => $revA->id, 'debit' => 5000.5, 'credit' => 0, 'branch_id' => $branch->id]);
            JournalEntryLine::factory()->create(['journal_entry_id' => $neg->id, 'account_id' => $expB->id, 'debit' => 0, 'credit' => 200.5, 'branch_id' => $branch->id]);
        }
    }

    // Draft dan jurnal perusahaan lain tidak boleh ikut.
    $draft = JournalEntry::factory()->create(['fiscal_year_id' => $fy->id, 'status' => 'draft', 'entry_date' => '2026-05-10', 'company_id' => $companyId, 'book_code' => 'STATUTORY']);
    JournalEntryLine::factory()->create(['journal_entry_id' => $draft->id, 'account_id' => $revA->id, 'debit' => 0, 'credit' => 8888, 'branch_id' => $branch->id]);
    $foreign = JournalEntry::factory()->create(['fiscal_year_id' => $fy->id, 'status' => 'posted', 'entry_date' => '2026-05-10', 'company_id' => $otherCompany->id, 'book_code' => 'STATUTORY']);
    JournalEntryLine::factory()->create(['journal_entry_id' => $foreign->id, 'account_id' => $revA->id, 'debit' => 0, 'credit' => 7777, 'branch_id' => $branch->id]);

    $referenceTrends = static function (int $fyId, ?int $branchId, ?int $companyId, string $bookCode) use ($coaVersion): array {
        $fy = FiscalYear::findOrFail($fyId);
        $rows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.fiscal_year_id', $fyId)
            ->where('journal_entries.status', 'posted')
            ->where('accounts.coa_version_id', $coaVersion->id)
            ->whereIn('accounts.type', ['revenue', 'expense'])
            ->when($branchId !== null, fn ($q) => $q->where('journal_entry_lines.branch_id', $branchId))
            ->tap(fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
            ->tap(fn ($q) => BookQueryScope::apply($q, 'journal_entries.book_code', $companyId, $bookCode))
            ->select([
                'journal_entries.entry_date as entry_date',
                'accounts.type as account_type',
                'journal_entry_lines.debit as debit',
                'journal_entry_lines.credit as credit',
            ])
            ->get();

        $dataByMonth = [];
        foreach ($rows as $row) {
            $month = Carbon::parse((string) $row->entry_date)->month;
            $debit = (float) $row->debit;
            $credit = (float) $row->credit;
            $dataByMonth[$month] ??= ['revenue' => 0.0, 'expenses' => 0.0];
            if ($row->account_type === 'revenue') {
                $dataByMonth[$month]['revenue'] += $credit - $debit;
            } else {
                $dataByMonth[$month]['expenses'] += $debit - $credit;
            }
        }

        $months = [];
        $startMonth = (int) $fy->start_date->format('n');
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
    };

    foreach ([null, $branch->id] as $branchId) {
        $actual = $service->getMonthlyTrends($fy->id, $branchId, $companyId, 'STATUTORY');
        $expected = $referenceTrends($fy->id, $branchId, $companyId, 'STATUTORY');
        expect($actual)->toHaveCount(12);
        foreach ($actual as $idx => $row) {
            expect($row['month'])->toBe($expected[$idx]['month'])
                ->and($row['label'])->toBe($expected[$idx]['label'])
                ->and(round($row['revenue'], 6))->toBe(round($expected[$idx]['revenue'], 6))
                ->and(round($row['expenses'], 6))->toBe(round($expected[$idx]['expenses'], 6))
                ->and(round($row['net_income'], 6))->toBe(round($expected[$idx]['net_income'], 6));
        }

        // Bulan Mei (5) tanpa baris posted yang cocok bernilai nol.
        $may = collect($actual)->firstWhere('month', 5);
        expect((float) $may['revenue'])->toBe(0.0)->and((float) $may['expenses'])->toBe(0.0);
    }

    expect($service->getMonthlyTrends($fy->id, $branch->id, $companyId, 'STATUTORY'))
        ->toBe($referenceTrends($fy->id, $branch->id, $companyId, 'STATUTORY'));
});

test('dashboard memo scope refreshes figures between sequential requests', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['financial_dashboard']), ['*']);

    $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
    $coaVersion = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);
    $revenueAccount = Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'level' => 1,
        'parent_id' => null,
    ]);

    $makeEntry = function (float $amount) use ($fiscalYear, $revenueAccount): void {
        $journalEntry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $journalEntry->id,
            'account_id' => $revenueAccount->id,
            'debit' => 0,
            'credit' => $amount,
        ]);
    };

    $makeEntry(500000);
    $first = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}")->assertOk();
    expect((float) $first->json('kpis.revenue.value'))->toBe(500000.0);

    $makeEntry(250000);
    $second = getJson("/api/financial-dashboard?fiscal_year_id={$fiscalYear->id}")->assertOk();
    expect((float) $second->json('kpis.revenue.value'))->toBe(750000.0);
});

test('financial report service memo cache never persists outside active scope', function () {
    $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
    $coaVersion = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);
    $revenueAccount = Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'level' => 1,
        'parent_id' => null,
    ]);

    /** @var FinancialReportService $service */
    $service = app(FinancialReportService::class);

    $service->beginPostedSumsMemoScope();
    try {
        $service->getIncomeStatement($fiscalYear->id, companyId: $revenueAccount->company_id);
    } finally {
        $service->endPostedSumsMemoScope();
        $service->endPostedSumsMemoScope();
    }

    $journalEntry = JournalEntry::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'posted',
    ]);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journalEntry->id,
        'account_id' => $revenueAccount->id,
        'debit' => 0,
        'credit' => 123456,
    ]);

    $report = $service->getIncomeStatement($fiscalYear->id, companyId: $revenueAccount->company_id);
    expect(round((float) ($report['totals']['revenue'] ?? 0), 2))->toBe(123456.0);
});

test('dashboard memo scope shares one posted sums aggregate per fiscal year and matches non-memo reports', function () {
    $branch = Branch::factory()->create();
    $currentYear = FiscalYear::factory()->create([
        'name' => 'FY-2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $comparisonYear = FiscalYear::factory()->create([
        'name' => 'FY-2025',
        'start_date' => '2025-01-01',
        'end_date' => '2025-12-31',
        'status' => 'closed',
    ]);
    $coaCurrent = CoaVersion::factory()->create(['fiscal_year_id' => $currentYear->id, 'status' => 'active']);
    $coaComparison = CoaVersion::factory()->create(['fiscal_year_id' => $comparisonYear->id, 'status' => 'active']);

    $makeAccounts = fn (CoaVersion $version): array => [
        'revenue' => Account::factory()->create(['coa_version_id' => $version->id, 'code' => '41000', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 1, 'parent_id' => null]),
        'expense' => Account::factory()->create(['coa_version_id' => $version->id, 'code' => '51000', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 1, 'parent_id' => null]),
        'cash' => Account::factory()->create(['coa_version_id' => $version->id, 'code' => '11100', 'type' => 'asset', 'normal_balance' => 'debit', 'level' => 1, 'parent_id' => null]),
    ];
    $currentAccounts = $makeAccounts($coaCurrent);
    $comparisonAccounts = $makeAccounts($coaComparison);
    $companyId = (int) $currentAccounts['revenue']->company_id;

    foreach ([[$currentYear, $currentAccounts, 3], [$comparisonYear, $comparisonAccounts, 2]] as [$year, $accts, $mult]) {
        $entry = JournalEntry::factory()->create([
            'fiscal_year_id' => $year->id,
            'status' => 'posted',
            'entry_date' => $year->start_date->copy()->addDays(10)->toDateString(),
        ]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $accts['cash']->id, 'branch_id' => $branch->id, 'debit' => 100000 * $mult, 'credit' => 0]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $accts['expense']->id, 'branch_id' => $branch->id, 'debit' => 40000 * $mult, 'credit' => 0]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $accts['revenue']->id, 'branch_id' => $branch->id, 'debit' => 0, 'credit' => 140000 * $mult]);
    }

    /** @var FinancialReportService $service */
    $service = app(FinancialReportService::class);

    $expectedIs = $service->getIncomeStatement($currentYear->id, $comparisonYear->id);
    $expectedBs = $service->getBalanceSheet($currentYear->id, $comparisonYear->id);

    $aggregateByFy = [];
    DB::listen(function ($query) use (&$aggregateByFy): void {
        if (str_contains($query->sql, 'posted_debit_sum') && ! str_contains($query->sql, 'not like')) {
            $firstId = (int) ($query->bindings[0] ?? 0);
            $aggregateByFy[$firstId] = ($aggregateByFy[$firstId] ?? 0) + 1;
        }
    });

    $data = app(GetFinancialDashboardDataAction::class)->execute($currentYear->id, $comparisonYear->id);

    expect($aggregateByFy[$currentYear->id] ?? 0)->toBe(1)
        ->and($aggregateByFy[$comparisonYear->id] ?? 0)->toBe(1)
        ->and(array_sum($aggregateByFy))->toBe(2)
        ->and($data['kpis']['revenue']['value'])->toBe($expectedIs['totals']['revenue'])
        ->and($data['kpis']['expenses']['value'])->toBe($expectedIs['totals']['expense'])
        ->and($data['kpis']['total_assets']['value'])->toBe($expectedBs['totals']['assets'])
        ->and((float) $data['kpis']['revenue']['value'])->toBe(420000.0);
});

test('monthly trends return twelve zero months safely when COA version has no revenue or expense accounts', function () {
    $fiscalYear = FiscalYear::factory()->create([
        'name' => 'FY-NoPL',
        'start_date' => '2024-07-01',
        'end_date' => '2025-06-30',
        'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $asset = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'type' => 'asset', 'normal_balance' => 'debit']);
    $entry = JournalEntry::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'posted', 'entry_date' => '2024-09-10']);
    JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $asset->id, 'debit' => 50000, 'credit' => 0]);

    $trends = app(FinancialReportService::class)->getMonthlyTrends($fiscalYear->id, companyId: (int) $asset->company_id);

    expect($trends)->toHaveCount(12)
        ->and(array_column($trends, 'month'))->toBe([7, 8, 9, 10, 11, 12, 1, 2, 3, 4, 5, 6])
        ->and(array_column($trends, 'revenue'))->toBe(array_fill(0, 12, 0.0))
        ->and(array_column($trends, 'expenses'))->toBe(array_fill(0, 12, 0.0));
});
