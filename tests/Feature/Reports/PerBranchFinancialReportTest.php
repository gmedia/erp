<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('reports');

// Seed is shared across this file's tests; reset migration state so the next file re-migrates.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

beforeEach(function () {
    // Dataset demo di-seed sekali per proses oleh RefreshDatabaseSeededOnce.

    $this->fiscalYear = FiscalYear::where('status', 'open')->firstOrFail();
    /** @var CoaVersion $coaVersion */
    $coaVersion = $this->fiscalYear->coaVersions()->where('status', 'active')->firstOrFail();
    $this->coaVersion = $coaVersion;
    $this->accountMap = Account::where('coa_version_id', $coaVersion->id)
        ->pluck('id', 'code')
        ->toArray();

    $this->user = User::firstOrFail();
    $this->branchA = Branch::factory()->create(['name' => 'Branch A']);
    $this->branchB = Branch::factory()->create(['name' => 'Branch B']);

    $this->service = app(FinancialReportService::class);
});

/**
 * @param  list<array{0: string, 1: int, 2: int}>  $lines
 */
function seedBranchJournal(FiscalYear $fiscalYear, array $accountMap, User $user, ?int $branchId, string $entryNumber, array $lines): void
{
    $journal = JournalEntry::create([
        'fiscal_year_id' => $fiscalYear->id,
        'entry_number' => $entryNumber,
        'entry_date' => '2026-02-01',
        'reference' => $entryNumber,
        'description' => 'Per-branch invariant fixture',
        'status' => 'posted',
        'branch_id' => $branchId,
        'created_by' => $user->id,
        'posted_by' => $user->id,
        'posted_at' => now(),
    ]);

    foreach ($lines as [$code, $debit, $credit]) {
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $accountMap[$code],
            'branch_id' => $branchId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => 'fixture',
        ]);
    }
}

function seedTwoBranchFixtures(object $ctx): void
{
    // Branch A: assets 1,400,000 = liabilities 400,000 + net income 1,000,000
    seedBranchJournal($ctx->fiscalYear, $ctx->accountMap, $ctx->user, $ctx->branchA->id, 'JV-A-1', [
        ['11110', 1000000, 0],
        ['41000', 0, 1000000],
    ]);
    seedBranchJournal($ctx->fiscalYear, $ctx->accountMap, $ctx->user, $ctx->branchA->id, 'JV-A-2', [
        ['11300', 400000, 0],
        ['21100', 0, 400000],
    ]);

    // Branch B: assets 400,000 = liabilities 0 + net income 400,000
    seedBranchJournal($ctx->fiscalYear, $ctx->accountMap, $ctx->user, $ctx->branchB->id, 'JV-B-1', [
        ['11110', 600000, 0],
        ['41000', 0, 600000],
    ]);
    seedBranchJournal($ctx->fiscalYear, $ctx->accountMap, $ctx->user, $ctx->branchB->id, 'JV-B-2', [
        ['52000', 200000, 0],
        ['11110', 0, 200000],
    ]);
}

test('per-branch trial balance self-balances (total debit == total credit)', function () {
    seedTwoBranchFixtures($this);

    foreach ([$this->branchA->id, $this->branchB->id] as $branchId) {
        $rows = $this->service->getTrialBalance($this->fiscalYear->id, $branchId);

        $totalDebit = collect($rows)->sum('debit');
        $totalCredit = collect($rows)->sum('credit');

        expect(round($totalDebit, 2))->toBe(round($totalCredit, 2));
    }
});

test('per-branch balance sheet balances (assets == liabilities + equity) with per-branch CYE', function () {
    seedTwoBranchFixtures($this);

    $reportA = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchA->id);
    expect(round($reportA['totals']['assets'], 2))->toBe(1400000.0);
    expect(round($reportA['totals']['liabilities'], 2))->toBe(400000.0);
    expect(round($reportA['totals']['equity'], 2))->toBe(1000000.0);
    expect(round($reportA['totals']['assets'], 2))
        ->toBe(round($reportA['totals']['liabilities'] + $reportA['totals']['equity'], 2));

    $reportB = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchB->id);
    expect(round($reportB['totals']['assets'], 2))->toBe(400000.0);
    expect(round($reportB['totals']['liabilities'], 2))->toBe(0.0);
    expect(round($reportB['totals']['equity'], 2))->toBe(400000.0);
    expect(round($reportB['totals']['assets'], 2))
        ->toBe(round($reportB['totals']['liabilities'] + $reportB['totals']['equity'], 2));
});

test('balance sheet CYE row equals per-branch net income', function () {
    seedTwoBranchFixtures($this);

    $reportA = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchA->id);

    $flattenEquity = function (array $nodes) use (&$flattenEquity): array {
        $flat = [];
        foreach ($nodes as $node) {
            $flat[] = $node;
            if (! empty($node['children'])) {
                $flat = array_merge($flat, $flattenEquity($node['children']));
            }
        }

        return $flat;
    };
    $cye = collect($flattenEquity($reportA['equity']))->firstWhere('code', '9999-CYE');
    expect($cye)->not->toBeNull();
    expect(round($cye['balance'], 2))->toBe(1000000.0);
});

test('omitting branchId reproduces company-wide behavior (backward compatible)', function () {
    seedTwoBranchFixtures($this);

    $companyWide = $this->service->getBalanceSheet($this->fiscalYear->id);
    $explicitNull = $this->service->getBalanceSheet($this->fiscalYear->id, null, null);

    expect(round($companyWide['totals']['assets'], 2))
        ->toBe(round($explicitNull['totals']['assets'], 2))
        ->and(round($companyWide['totals']['assets'], 2))
        ->toBe(round($companyWide['totals']['liabilities'] + $companyWide['totals']['equity'], 2))
        ->and($companyWide['totals']['assets'])->toBeGreaterThan(0);
});

test('null-branch journals do not break per-branch balancing', function () {
    seedTwoBranchFixtures($this);

    $reportA = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchA->id);

    expect(round($reportA['totals']['assets'], 2))
        ->toBe(round($reportA['totals']['liabilities'] + $reportA['totals']['equity'], 2));

    expect(round($reportA['totals']['assets'], 2))->toBe(1400000.0);
});

test('balance sheet endpoint accepts branch_id and scopes the report', function () {
    seedTwoBranchFixtures($this);
    $user = createTestUserWithPermissions(['balance_sheet_report']);

    Sanctum::actingAs($user, ['*']);
    $this->getJson('/api/reports/balance-sheet?fiscal_year_id=' . $this->fiscalYear->id . '&branch_id=' . $this->branchA->id)
        ->assertOk()
        ->assertJsonPath('report.totals.assets', 1400000)
        ->assertJsonPath('report.totals.liabilities', 400000)
        ->assertJsonPath('report.totals.equity', 1000000);
});

test('reports filter by line-level branch, not header branch', function () {
    $journal = JournalEntry::create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'entry_number' => 'JV-SPLIT-1',
        'entry_date' => '2026-02-01',
        'reference' => 'JV-SPLIT-1',
        'description' => 'Header A, lines split A/B',
        'status' => 'posted',
        'branch_id' => $this->branchA->id,
        'created_by' => $this->user->id,
        'posted_by' => $this->user->id,
        'posted_at' => now(),
    ]);

    JournalEntryLine::create([
        'journal_entry_id' => $journal->id,
        'account_id' => $this->accountMap['11110'],
        'branch_id' => $this->branchB->id,
        'debit' => 700000,
        'credit' => 0,
        'memo' => 'split line to B',
    ]);
    JournalEntryLine::create([
        'journal_entry_id' => $journal->id,
        'account_id' => $this->accountMap['41000'],
        'branch_id' => $this->branchA->id,
        'debit' => 0,
        'credit' => 700000,
        'memo' => 'split line to A',
    ]);

    $reportB = $this->service->getTrialBalance($this->fiscalYear->id, $this->branchB->id);
    $cashRowB = collect($reportB)->firstWhere('code', '11110');
    expect($cashRowB)->not->toBeNull();
    expect(round($cashRowB['debit'], 2))->toBe(700000.0);

    $reportA = $this->service->getTrialBalance($this->fiscalYear->id, $this->branchA->id);
    $cashRowA = collect($reportA)->firstWhere('code', '11110');
    expect(round((float) ($cashRowA['debit'] ?? 0), 2))->toBe(0.0);
});

test('balance sheet reclassifies clearing slice as Due From / Due To per branch', function () {
    $entry = JournalEntry::create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'entry_number' => 'JV-IBC-1',
        'entry_date' => '2026-02-01',
        'reference' => 'JV-IBC-1',
        'description' => 'Inter-branch cash transfer A -> B',
        'status' => 'posted',
        'branch_id' => null,
        'created_by' => $this->user->id,
        'posted_by' => $this->user->id,
        'posted_at' => now(),
    ]);

    // Branch A sends cash (net credit) -> clearing net debit for A (Due From).
    // Branch B receives cash (net debit) -> clearing net credit for B (Due To).
    $rows = [
        ['11110', $this->branchA->id, 0, 500000],
        ['1999-IBC', $this->branchA->id, 500000, 0],
        ['11110', $this->branchB->id, 500000, 0],
        ['1999-IBC', $this->branchB->id, 0, 500000],
    ];
    foreach ($rows as [$code, $branchId, $debit, $credit]) {
        JournalEntryLine::create([
            'journal_entry_id' => $entry->id,
            'account_id' => $this->accountMap[$code],
            'branch_id' => $branchId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => 'fixture',
        ]);
    }

    $reportA = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchA->id);
    $dueFromA = collect($reportA['assets'])->firstWhere('code', '1999-IBC');
    expect($dueFromA)->not->toBeNull();
    expect($dueFromA['name'])->toBe('Due From Branches');
    expect(round($dueFromA['balance'], 2))->toBe(500000.0);
    expect(collect($reportA['liabilities'])->firstWhere('code', '1999-IBC'))->toBeNull();
    expect(round($reportA['totals']['assets'], 2))
        ->toBe(round($reportA['totals']['liabilities'] + $reportA['totals']['equity'], 2));

    $reportB = $this->service->getBalanceSheet($this->fiscalYear->id, null, $this->branchB->id);
    $dueToB = collect($reportB['liabilities'])->firstWhere('code', '1999-IBC');
    expect($dueToB)->not->toBeNull();
    expect($dueToB['name'])->toBe('Due To Branches');
    expect(round($dueToB['balance'], 2))->toBe(500000.0);
    expect(collect($reportB['assets'])->firstWhere('code', '1999-IBC'))->toBeNull();
    expect(round($reportB['totals']['assets'], 2))
        ->toBe(round($reportB['totals']['liabilities'] + $reportB['totals']['equity'], 2));
});

test('company-wide balance sheet does not reclassify clearing (byte-identical)', function () {
    seedTwoBranchFixtures($this);

    $companyWide = $this->service->getBalanceSheet($this->fiscalYear->id);

    expect(collect($companyWide['liabilities'])->firstWhere('code', '1999-IBC'))->toBeNull();
    expect(collect($companyWide['assets'])->firstWhere('name', 'Due From Branches'))->toBeNull();
});

test('balance sheet export validates branch_id', function () {
    $user = createTestUserWithPermissions(['balance_sheet_report']);

    Sanctum::actingAs($user, ['*']);
    $this->postJson('/api/reports/balance-sheet/export', [
        'fiscal_year_id' => $this->fiscalYear->id,
        'branch_id' => 999999,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);
});

test('per-branch income statement scopes revenue, expense, and net income', function () {
    seedTwoBranchFixtures($this);

    $reportA = $this->service->getIncomeStatement($this->fiscalYear->id, null, $this->branchA->id);
    expect(round($reportA['totals']['revenue'], 2))->toBe(1000000.0);
    expect(round($reportA['totals']['expense'], 2))->toBe(0.0);
    expect(round($reportA['totals']['net_income'], 2))->toBe(1000000.0);

    $reportB = $this->service->getIncomeStatement($this->fiscalYear->id, null, $this->branchB->id);
    expect(round($reportB['totals']['revenue'], 2))->toBe(600000.0);
    expect(round($reportB['totals']['expense'], 2))->toBe(200000.0);
    expect(round($reportB['totals']['net_income'], 2))->toBe(400000.0);
});

test('per-branch comparative report scopes all sections', function () {
    seedTwoBranchFixtures($this);

    $reportA = $this->service->getComparativeReport($this->fiscalYear->id, null, $this->branchA->id);
    expect(round($reportA['totals']['assets'], 2))->toBe(1400000.0);
    expect(round($reportA['totals']['liabilities'], 2))->toBe(400000.0);
    expect(round($reportA['totals']['revenues'], 2))->toBe(1000000.0);
    expect(round($reportA['totals']['expenses'], 2))->toBe(0.0);

    $reportB = $this->service->getComparativeReport($this->fiscalYear->id, null, $this->branchB->id);
    expect(round($reportB['totals']['assets'], 2))->toBe(400000.0);
    expect(round($reportB['totals']['revenues'], 2))->toBe(600000.0);
    expect(round($reportB['totals']['expenses'], 2))->toBe(200000.0);
});

test('omitting branchId reproduces company-wide income statement', function () {
    seedTwoBranchFixtures($this);

    // Partisi lengkap: seluruh cabang yang punya baris jurnal di tahun fiskal ini
    // (termasuk cabang dari data demo), bukan hanya fixture Branch A/B.
    $branchIds = JournalEntryLine::query()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.fiscal_year_id', $this->fiscalYear->id)
        ->where('journal_entries.status', 'posted')
        ->where('journal_entries.book_code', 'STATUTORY')
        ->whereNotNull('journal_entry_lines.branch_id')
        ->distinct()
        ->pluck('journal_entry_lines.branch_id')
        ->all();

    $scopedSum = collect($branchIds)->sum(
        fn (int $branchId) => $this->service
            ->getIncomeStatement($this->fiscalYear->id, null, $branchId)['totals']['net_income'],
    );
    $companyWide = $this->service->getIncomeStatement($this->fiscalYear->id);

    // Persamaan tepat: company-wide = Σ semua cabang + jurnal tanpa cabang (branch_id NULL).
    // Net income baris tanpa cabang dihitung langsung dari baris jurnal, bukan dari asumsi.
    // Partisi memakai kunci yang sama dengan laporan: branch pada BARIS (bukan header).
    $nullBranchNetIncome = (float) JournalEntryLine::query()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('journal_entries.fiscal_year_id', $this->fiscalYear->id)
        ->where('journal_entries.status', 'posted')
        ->where('journal_entries.book_code', 'STATUTORY')
        ->whereNull('journal_entry_lines.branch_id')
        ->whereIn('accounts.type', ['revenue', 'expense'])
        ->selectRaw('COALESCE(SUM(journal_entry_lines.credit - journal_entry_lines.debit), 0) AS net')
        ->value('net');

    expect(round($companyWide['totals']['net_income'], 2))
        ->toBe(round($scopedSum + $nullBranchNetIncome, 2));
});

test('income statement endpoint accepts branch_id and scopes the report', function () {
    seedTwoBranchFixtures($this);
    $user = createTestUserWithPermissions(['income_statement_report']);

    Sanctum::actingAs($user, ['*']);
    $this->getJson('/api/reports/income-statement?fiscal_year_id=' . $this->fiscalYear->id . '&branch_id=' . $this->branchA->id)
        ->assertOk()
        ->assertJsonPath('report.totals.revenue', 1000000)
        ->assertJsonPath('report.totals.expense', 0)
        ->assertJsonPath('report.totals.net_income', 1000000);
});

test('comparative endpoint accepts branch_id and scopes the report', function () {
    seedTwoBranchFixtures($this);
    $user = createTestUserWithPermissions(['comparative_report']);

    Sanctum::actingAs($user, ['*']);
    $this->getJson('/api/reports/comparative?fiscal_year_id=' . $this->fiscalYear->id . '&branch_id=' . $this->branchB->id)
        ->assertOk()
        ->assertJsonPath('report.totals.revenues', 600000)
        ->assertJsonPath('report.totals.expenses', 200000);
});

test('income statement export validates branch_id', function () {
    $user = createTestUserWithPermissions(['income_statement_report']);

    Sanctum::actingAs($user, ['*']);
    $this->postJson('/api/reports/income-statement/export', [
        'fiscal_year_id' => $this->fiscalYear->id,
        'branch_id' => 999999,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);
});

test('comparative export validates branch_id', function () {
    $user = createTestUserWithPermissions(['comparative_report']);

    Sanctum::actingAs($user, ['*']);
    $this->postJson('/api/reports/comparative/export', [
        'fiscal_year_id' => $this->fiscalYear->id,
        'branch_id' => 999999,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['branch_id']);
});
