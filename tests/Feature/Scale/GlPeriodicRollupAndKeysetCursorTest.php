<?php

use App\Actions\PeriodClosings\ReopenPeriodAction;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Accounting\GlPeriodicBalanceRollupService;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('general-ledger');

function glScale1685DefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

function glScale1685FiscalYear(int $year = 2026): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
}

function glScale1685Account(string $code, string $type, string $normalBalance): Account
{
    return Account::factory()->create([
        'code' => $code,
        'name' => 'Account ' . $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
    ]);
}

/**
 * @param  list<array{0: Account, 1: string|int|float, 2: string|int|float}>  $lines
 */
function glScale1685JournalEntry(
    Company $company,
    FiscalYear $fiscalYear,
    string $entryNumber,
    string $entryDate,
    string $bookCode,
    array $lines,
    string $status = 'posted',
    string $journalType = 'general',
    ?Branch $branch = null,
): JournalEntry {
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'book_code' => $bookCode,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_number' => $entryNumber,
        'entry_date' => $entryDate,
        'status' => $status,
        'journal_type' => $journalType,
        'branch_id' => $branch?->id,
    ]);

    foreach ($lines as [$account, $debit, $credit]) {
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'branch_id' => $branch?->id,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    return $entry;
}

function glScale1685ClosedMonth(
    Company $company,
    FiscalYear $fiscalYear,
    string $bookCode,
    int $year,
    int $month,
    ?Account $retainedEarnings = null,
    string $closingType = 'monthly',
): PeriodClosing {
    return PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'book_code' => $bookCode,
        'fiscal_year_id' => $fiscalYear->id,
        'period_year' => $year,
        'period_month' => $closingType === 'annual' ? null : $month,
        'closing_type' => $closingType,
        'status' => 'closed',
        'closed_at' => now()->subMinute(),
        'retained_earnings_account_id' => $retainedEarnings?->id,
    ]);
}

/**
 * @param  list<string>  $bookCodes
 * @return array<int, array{debit_total: string, credit_total: string}>
 */
function glScale1685RawTotals(
    Company $company,
    FiscalYear $fiscalYear,
    array $bookCodes,
    string $startDate,
    string $endDate,
    bool $excludeClosingEntries,
): array {
    $closingCase = "CASE WHEN journal_entries.journal_type = 'closing'"
        . " OR journal_entries.entry_number LIKE 'CL-%'"
        . " OR journal_entries.entry_number LIKE '%-CL-%'"
        . ' THEN 1 ELSE 0 END';

    $query = DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.company_id', $company->id)
        ->where('journal_entries.fiscal_year_id', $fiscalYear->id)
        ->where('journal_entries.status', 'posted')
        ->whereIn('journal_entries.book_code', $bookCodes)
        ->where('journal_entries.entry_date', '>=', $startDate)
        ->where('journal_entries.entry_date', '<=', $endDate)
        ->groupBy('journal_entry_lines.account_id')
        ->select('journal_entry_lines.account_id')
        ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) AS debit_total')
        ->selectRaw('COALESCE(SUM(journal_entry_lines.credit), 0) AS credit_total');

    if ($excludeClosingEntries) {
        $query->whereRaw("{$closingCase} = 0");
    }

    $totals = [];

    foreach ($query->get() as $row) {
        $debit = bcadd('0.00', (string) $row->debit_total, 2);
        $credit = bcadd('0.00', (string) $row->credit_total, 2);

        if (bccomp($debit, '0.00', 2) === 0 && bccomp($credit, '0.00', 2) === 0) {
            continue;
        }

        $totals[(int) $row->account_id] = [
            'debit_total' => $debit,
            'credit_total' => $credit,
        ];
    }

    ksort($totals);

    return $totals;
}

/**
 * @param  array<int, array{debit_total: string, credit_total: string}>  $totals
 * @return array<int, array{debit_total: string, credit_total: string}>
 */
function glScale1685SortTotals(array $totals): array
{
    ksort($totals);

    return $totals;
}

test('covering indexes exist and EXPLAIN uses them for account-filtered scans', function () {
    expect(Schema::hasIndex('journal_entry_lines', 'jel_entry_branch_acct_dc_cov_idx'))->toBeTrue()
        ->and(Schema::hasIndex('journal_entry_lines', 'jel_acct_entry_id_branch_dc_cov_idx'))->toBeTrue()
        ->and(Schema::hasIndex('stock_movements', 'sm_company_prod_date_id_cursor_idx'))->toBeTrue()
        ->and(Schema::hasColumns('account_balances', [
            'regular_debit_total',
            'regular_credit_total',
            'closing_debit_total',
            'closing_credit_total',
        ]))->toBeTrue();

    $company = glScale1685DefaultCompany();
    $fiscalYear = glScale1685FiscalYear();
    $cash = glScale1685Account('1010', 'asset', 'debit');
    $revenue = glScale1685Account('4010', 'revenue', 'credit');

    $entry = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000101',
        '2026-01-10',
        'STATUTORY',
        [[$cash, 100, 0], [$revenue, 0, 100]],
    );

    $accountExplain = DB::selectOne(
        'EXPLAIN SELECT id, account_id, journal_entry_id, branch_id, debit, credit FROM journal_entry_lines WHERE account_id = ?',
        [$cash->id],
    );

    expect((string) ($accountExplain->possible_keys ?? ''))->toContain('jel_acct_entry_id_branch_dc_cov_idx')
        ->and((string) ($accountExplain->Extra ?? ''))->not->toContain('Using temporary');

    $entryExplain = DB::selectOne(
        'EXPLAIN SELECT journal_entry_id, branch_id, account_id, debit, credit FROM journal_entry_lines WHERE journal_entry_id = ?',
        [$entry->id],
    );

    expect((string) ($entryExplain->possible_keys ?? ''))->toContain('jel_entry_branch_acct_dc_cov_idx');

    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create(['company_id' => $company->id]);
    $movement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'company_id' => $company->id,
        'moved_at' => '2026-01-10 10:00:00',
    ]);

    $movementExplain = DB::selectOne(
        'EXPLAIN SELECT id, product_id, moved_at FROM stock_movements WHERE company_id = ? AND product_id = ? ORDER BY moved_at, id LIMIT 10',
        [$company->id, $product->id],
    );

    expect((string) ($movementExplain->possible_keys ?? ''))->toContain('sm_company_prod_date_id_cursor_idx')
        ->and((string) ($movementExplain->Extra ?? ''))->not->toContain('Using temporary')
        ->and($movement->id)->toBeInt();
});

test('periodic rollup has exact BCMath parity for statutory and extension books', function () {
    $company = glScale1685DefaultCompany();
    $fiscalYear = glScale1685FiscalYear();
    $cash = glScale1685Account('1010', 'asset', 'debit');
    $revenue = glScale1685Account('4010', 'revenue', 'credit');
    $expense = glScale1685Account('5010', 'expense', 'debit');
    $retained = glScale1685Account('3010', 'equity', 'credit');

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000201',
        '2026-01-10',
        'STATUTORY',
        [[$cash, '1000.00', '0.00'], [$revenue, '0.00', '1000.00']],
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000202',
        '2026-01-15',
        'IFRS',
        [[$cash, '250.00', '0.00'], [$revenue, '0.00', '250.00']],
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'CL-900-20260131000000-ABC',
        '2026-01-31',
        'STATUTORY',
        [[$revenue, '1000.00', '0.00'], [$retained, '0.00', '1000.00']],
        journalType: 'closing',
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000203',
        '2026-02-10',
        'STATUTORY',
        [[$expense, '300.00', '0.00'], [$cash, '0.00', '300.00']],
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000204',
        '2026-02-20',
        'IFRS',
        [[$expense, '50.00', '0.00'], [$cash, '0.00', '50.00']],
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-CL-02',
        '2026-02-28',
        'IFRS',
        [[$revenue, '250.00', '0.00'], [$retained, '0.00', '250.00']],
    );

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        foreach ([1, 2] as $month) {
            glScale1685ClosedMonth($company, $fiscalYear, $bookCode, 2026, $month, $retained);
        }
    }

    $service = app(GlPeriodicBalanceRollupService::class);

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        foreach ([1, 2] as $month) {
            $count = $service->rebuildPeriod($company->id, $fiscalYear->id, 2026, $month, $bookCode);
            expect($count)->toBeGreaterThan(0);
        }
    }

    $statutoryJanuaryCash = AccountBalance::query()
        ->where('company_id', $company->id)
        ->where('book_code', 'STATUTORY')
        ->where('account_id', $cash->id)
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('period_year', 2026)
        ->where('period_month', 1)
        ->firstOrFail();

    expect((string) $statutoryJanuaryCash->regular_debit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryCash->regular_credit_total)->toBe('0.00')
        ->and((string) $statutoryJanuaryCash->closing_debit_total)->toBe('0.00')
        ->and((string) $statutoryJanuaryCash->closing_credit_total)->toBe('0.00')
        ->and((string) $statutoryJanuaryCash->debit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryCash->credit_total)->toBe('0.00')
        ->and((string) $statutoryJanuaryCash->movement)->toBe('1000.00')
        ->and($statutoryJanuaryCash->last_recalculated_at)->not->toBeNull();

    $statutoryJanuaryRevenue = AccountBalance::query()
        ->where('company_id', $company->id)
        ->where('book_code', 'STATUTORY')
        ->where('account_id', $revenue->id)
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('period_year', 2026)
        ->where('period_month', 1)
        ->firstOrFail();

    expect((string) $statutoryJanuaryRevenue->regular_credit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryRevenue->closing_debit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryRevenue->debit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryRevenue->credit_total)->toBe('1000.00')
        ->and((string) $statutoryJanuaryRevenue->movement)->toBe('0.00');

    $ifrsFebruaryRevenue = AccountBalance::query()
        ->where('company_id', $company->id)
        ->where('book_code', 'IFRS')
        ->where('account_id', $revenue->id)
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('period_year', 2026)
        ->where('period_month', 2)
        ->firstOrFail();

    expect((string) $ifrsFebruaryRevenue->closing_debit_total)->toBe('250.00')
        ->and((string) $ifrsFebruaryRevenue->regular_debit_total)->toBe('0.00');

    $startDate = '2026-01-01';
    $endDate = '2026-02-28';

    $statutoryWithClosing = $service->readClosedRangeTotals(
        $company->id,
        $fiscalYear->id,
        $startDate,
        $endDate,
        'STATUTORY',
        false,
    );
    $statutoryWithoutClosing = $service->readClosedRangeTotals(
        $company->id,
        $fiscalYear->id,
        $startDate,
        $endDate,
        'STATUTORY',
        true,
    );
    $ifrsWithClosing = $service->readClosedRangeTotals(
        $company->id,
        $fiscalYear->id,
        $startDate,
        $endDate,
        'IFRS',
        false,
    );
    $ifrsWithoutClosing = $service->readClosedRangeTotals(
        $company->id,
        $fiscalYear->id,
        $startDate,
        $endDate,
        'IFRS',
        true,
    );

    expect(glScale1685SortTotals($statutoryWithClosing ?? []))->toBe(glScale1685RawTotals(
        $company,
        $fiscalYear,
        ['STATUTORY'],
        $startDate,
        $endDate,
        false,
    ))
        ->and(glScale1685SortTotals($statutoryWithoutClosing ?? []))->toBe(glScale1685RawTotals(
            $company,
            $fiscalYear,
            ['STATUTORY'],
            $startDate,
            $endDate,
            true,
        ))
        ->and(glScale1685SortTotals($ifrsWithClosing ?? []))->toBe(glScale1685RawTotals(
            $company,
            $fiscalYear,
            ['STATUTORY', 'IFRS'],
            $startDate,
            $endDate,
            false,
        ))
        ->and(glScale1685SortTotals($ifrsWithoutClosing ?? []))->toBe(glScale1685RawTotals(
            $company,
            $fiscalYear,
            ['STATUTORY', 'IFRS'],
            $startDate,
            $endDate,
            true,
        ));

    expect($ifrsWithoutClosing[$revenue->id]['credit_total'] ?? null)->toBe('1250.00');
});

test('closed-range fast-path guards and reopen invalidation', function () {
    $company = glScale1685DefaultCompany();
    $fiscalYear = glScale1685FiscalYear();
    $cash = glScale1685Account('1010', 'asset', 'debit');
    $revenue = glScale1685Account('4010', 'revenue', 'credit');
    $retained = glScale1685Account('3010', 'equity', 'credit');
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000301',
        '2026-01-10',
        'STATUTORY',
        [[$cash, '400.00', '0.00'], [$revenue, '0.00', '400.00']],
        branch: $branch,
    );

    glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000302',
        '2026-01-12',
        'IFRS',
        [[$cash, '50.00', '0.00'], [$revenue, '0.00', '50.00']],
        branch: $branch,
    );

    $statutoryClosing = glScale1685ClosedMonth($company, $fiscalYear, 'STATUTORY', 2026, 1, $retained);
    glScale1685ClosedMonth($company, $fiscalYear, 'IFRS', 2026, 1, $retained);
    glScale1685ClosedMonth($company, $fiscalYear, 'STATUTORY', 2026, 2, $retained);
    glScale1685ClosedMonth($company, $fiscalYear, 'IFRS', 2026, 2, $retained);

    $service = app(GlPeriodicBalanceRollupService::class);

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        foreach ([1, 2] as $month) {
            $service->rebuildPeriod($company->id, $fiscalYear->id, 2026, $month, $bookCode);
        }
    }

    expect($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-31'))
        ->not->toBeNull()
        ->and($service->readClosedRangeTotals(
            $company->id,
            $fiscalYear->id,
            '2026-01-01',
            '2026-01-31',
            'STATUTORY',
            false,
            $branch->id,
        ))->toBeNull()
        ->and($service->readClosedRangeTotals(
            $company->id,
            $fiscalYear->id,
            '2026-01-01',
            '2026-01-31',
            'STATUTORY',
            false,
            null,
            99,
        ))->toBeNull()
        ->and($service->readClosedRangeTotals(
            $company->id,
            $fiscalYear->id,
            '2026-01-01',
            '2026-01-31',
            'STATUTORY',
            false,
            null,
            null,
            true,
        ))->toBeNull()
        ->and($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-02', '2026-01-31'))
        ->toBeNull()
        ->and($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-15'))
        ->toBeNull();

    $statutoryBalance = AccountBalance::query()
        ->where('company_id', $company->id)
        ->where('book_code', 'STATUTORY')
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('period_year', 2026)
        ->where('period_month', 1)
        ->firstOrFail();

    $statutoryBalance->update(['last_recalculated_at' => Carbon::parse('2026-01-01 00:00:00')]);
    expect($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-31'))
        ->toBeNull();

    $service->rebuildPeriod($company->id, $fiscalYear->id, 2026, 1, 'STATUTORY');
    expect($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-31'))
        ->not->toBeNull();

    app(ReopenPeriodAction::class)->execute($statutoryClosing);

    expect($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-31', 'STATUTORY'))
        ->toBeNull()
        ->and($service->readClosedRangeTotals($company->id, $fiscalYear->id, '2026-01-01', '2026-01-31', 'IFRS'))
        ->toBeNull();

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        expect(AccountBalance::query()
            ->where('company_id', $company->id)
            ->where('book_code', $bookCode)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('period_year', 2026)
            ->where('period_month', 1)
            ->whereNotNull('last_recalculated_at')
            ->exists())->toBeFalse();
    }

    $service->rebuildPeriod($company->id, $fiscalYear->id, 2026, 2, 'STATUTORY');
    $annualClosing = glScale1685ClosedMonth(
        $company,
        $fiscalYear,
        'STATUTORY',
        2026,
        12,
        $retained,
        'annual',
    );

    expect($service->invalidateForClosing($annualClosing))->toBeGreaterThan(0)
        ->and(AccountBalance::query()
            ->where('company_id', $company->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereNotNull('last_recalculated_at')
            ->exists())->toBeFalse();
});

test('three-tuple journal cursor and two-tuple stock cursor paginate deterministically', function () {
    $company = glScale1685DefaultCompany();
    $fiscalYear = glScale1685FiscalYear();
    $cash = glScale1685Account('1010', 'asset', 'debit');
    $revenue = glScale1685Account('4010', 'revenue', 'credit');
    $otherCompany = Company::factory()->create();

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    $entryOne = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000401',
        '2026-03-15',
        'STATUTORY',
        [[$cash, '10.00', '0.00'], [$revenue, '0.00', '10.00']],
    );
    $entryTwo = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000402',
        '2026-03-15',
        'STATUTORY',
        [[$cash, '20.00', '0.00'], [$revenue, '0.00', '20.00'], [$cash, '5.00', '0.00']],
    );
    $entryThree = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000403',
        '2026-03-15',
        'STATUTORY',
        [[$cash, '30.00', '0.00'], [$revenue, '0.00', '30.00']],
    );

    $expectedLineIds = JournalEntryLine::query()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.company_id', $company->id)
        ->where('journal_entries.book_code', 'STATUTORY')
        ->where('journal_entries.status', 'posted')
        ->orderBy('journal_entries.entry_date')
        ->orderBy('journal_entries.id')
        ->orderBy('journal_entry_lines.id')
        ->pluck('journal_entry_lines.id')
        ->map(static fn (mixed $id): int => (int) $id)
        ->all();

    expect($expectedLineIds)->toHaveCount(7);

    $draftEntry = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000404',
        '2026-03-15',
        'STATUTORY',
        [[$cash, '40.00', '0.00'], [$revenue, '0.00', '40.00']],
        status: 'draft',
    );
    $ifrsEntry = glScale1685JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000405',
        '2026-03-15',
        'IFRS',
        [[$cash, '50.00', '0.00'], [$revenue, '0.00', '50.00']],
    );
    $foreignEntry = glScale1685JournalEntry(
        $otherCompany,
        $fiscalYear,
        'JV-2026-000406',
        '2026-03-15',
        'STATUTORY',
        [[$cash, '60.00', '0.00'], [$revenue, '0.00', '60.00']],
    );

    $user = createTestUserWithPermissions(['general_ledger_report', 'stock_movement']);
    Sanctum::actingAs($user, ['*']);

    $seenJournalLineIds = [];
    $cursor = null;
    $lastMeta = null;
    $pages = 0;

    do {
        $params = ['per_page' => 2];

        if (is_array($cursor)) {
            $params = [...$params, ...$cursor];
        }

        $response = getJson('/api/gl-scale/journal-lines?' . http_build_query($params))->assertOk();
        $lastMeta = $response->json('meta');

        foreach ($response->json('data') as $row) {
            $seenJournalLineIds[] = (int) $row['id'];
        }

        $cursor = $lastMeta['next_cursor'];
        $pages++;
    } while ($lastMeta['has_more'] === true && $pages < 20);

    expect($seenJournalLineIds)->toBe($expectedLineIds)
        ->and(array_unique($seenJournalLineIds))->toHaveCount(7)
        ->and($lastMeta['has_more'])->toBeFalse()
        ->and($lastMeta['next_cursor'])->toBeNull();

    $draftLineIds = JournalEntryLine::query()
        ->where('journal_entry_id', $draftEntry->id)
        ->pluck('id')
        ->all();
    $ifrsLineIds = JournalEntryLine::query()
        ->where('journal_entry_id', $ifrsEntry->id)
        ->pluck('id')
        ->all();
    $foreignLineIds = JournalEntryLine::query()
        ->where('journal_entry_id', $foreignEntry->id)
        ->pluck('id')
        ->all();

    expect(array_intersect($seenJournalLineIds, $draftLineIds))->toBe([])
        ->and(array_intersect($seenJournalLineIds, $ifrsLineIds))->toBe([])
        ->and(array_intersect($seenJournalLineIds, $foreignLineIds))->toBe([]);

    $ifrsResponse = getJson('/api/gl-scale/journal-lines?book_code=IFRS&per_page=100')
        ->assertOk();
    $ifrsResponseIds = collect($ifrsResponse->json('data'))->pluck('id')->map(static fn ($id): int => (int) $id)->all();

    expect($ifrsResponseIds)->toHaveCount(9)
        ->and(array_intersect($ifrsResponseIds, $ifrsLineIds))->toHaveCount(2)
        ->and(array_intersect($ifrsResponseIds, $foreignLineIds))->toBe([])
        ->and($ifrsResponse->json('meta.per_page'))->toBe(100);

    expect(getJson('/api/gl-scale/journal-lines?per_page=1000')->assertOk()->json('meta.per_page'))->toBe(500)
        ->and(getJson('/api/gl-scale/journal-lines?per_page=0')->assertOk()->json('meta.per_page'))->toBe(1);

    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create(['company_id' => $company->id]);

    $movementIds = [];
    foreach (['2026-03-15 10:00:00', '2026-03-15 10:00:00', '2026-03-15 10:00:00', '2026-03-16 08:00:00', '2026-03-16 08:00:00'] as $movedAt) {
        $movementIds[] = StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'company_id' => $company->id,
            'moved_at' => $movedAt,
        ])->id;
    }

    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $foreignMovement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $otherWarehouse->id,
        'moved_at' => '2026-03-15 10:00:00',
    ]);

    expect($foreignMovement->fresh()->company_id)->toBe($otherCompany->id);

    $seenMovementIds = [];
    $cursor = null;
    $lastMeta = null;
    $pages = 0;

    do {
        $params = ['per_page' => 2];

        if (is_array($cursor)) {
            $params = [...$params, ...$cursor];
        }

        $response = getJson('/api/gl-scale/stock-movements?' . http_build_query($params))->assertOk();
        $lastMeta = $response->json('meta');

        foreach ($response->json('data') as $row) {
            $seenMovementIds[] = (int) $row['id'];
        }

        $cursor = $lastMeta['next_cursor'];
        $pages++;
    } while ($lastMeta['has_more'] === true && $pages < 20);

    expect($seenMovementIds)->toBe($movementIds)
        ->and(array_unique($seenMovementIds))->toHaveCount(5)
        ->and($seenMovementIds)->not->toContain($foreignMovement->id)
        ->and($lastMeta['has_more'])->toBeFalse()
        ->and($lastMeta['next_cursor'])->toBeNull();

    getJson('/api/gl-scale/stock-movements?warehouse_id=' . $otherWarehouse->id)
        ->assertForbidden();

    $filtered = getJson('/api/gl-scale/stock-movements?start_date=2026-03-15&end_date=2026-03-15&per_page=10')
        ->assertOk();
    expect($filtered->json('data'))->toHaveCount(3);
});

test('journal lines keyset pages match reference 3-tuple query across cursors scopes and selective filters', function () {
    $company = glScale1685DefaultCompany();
    $companyId = (int) $company->id;
    $otherCompany = Company::factory()->create();
    $fiscalYear = glScale1685FiscalYear(2026);
    $cash = glScale1685Account('21321', 'asset', 'debit');
    $revenue = glScale1685Account('42131', 'revenue', 'credit');
    $expense = glScale1685Account('52131', 'expense', 'debit');
    $branchA = Branch::factory()->create(['company_id' => $companyId]);
    $branchB = Branch::factory()->create(['company_id' => $companyId]);

    AccountingBook::query()->create([
        'company_id' => $companyId,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    $dates = ['2026-04-10', '2026-04-10', '2026-04-11', '2026-04-12'];
    $lineCounts = [5, 1, 2, 5, 3, 0, 5, 2];
    $pool = [$cash, $revenue, $expense];
    $branchesPool = [$branchA->id, $branchB->id, null];
    $entries = [];

    for ($i = 0; $i < 48; $i++) {
        $entry = JournalEntry::factory()->create([
            'company_id' => $companyId,
            'book_code' => $i % 7 === 0 ? 'IFRS' : 'STATUTORY',
            'fiscal_year_id' => $fiscalYear->id,
            'entry_number' => 'JV-KEYSET-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'entry_date' => $dates[intdiv($i, 12)],
            'status' => $i % 11 === 0 ? 'draft' : 'posted',
        ]);

        if ($i % 5 === 2) {
            // Baris legacy tanpa company_id harus ikut hanya saat perusahaan default aktif.
            DB::table('journal_entries')->where('id', $entry->id)->update(['company_id' => null]);
        } elseif ($i % 13 === 3) {
            DB::table('journal_entries')->where('id', $entry->id)->update(['company_id' => $otherCompany->id]);
        }

        $nLines = $lineCounts[$i % count($lineCounts)];
        for ($k = 0; $k < $nLines; $k++) {
            $account = $pool[($i + $k) % count($pool)];
            JournalEntryLine::factory()->create([
                'journal_entry_id' => $entry->id,
                'account_id' => $account->id,
                'branch_id' => $branchesPool[($i + $k) % count($branchesPool)],
                'debit' => 100 + $k,
                'credit' => 0,
            ]);
        }

        $entries[] = $entry;
    }

    Sanctum::actingAs(createTestUserWithPermissions(['general_ledger_report']), ['*']);

    $referenceQuery = static function (array $params) use ($companyId): QueryBuilder {
        $bookCode = BookQueryScope::normalizeBookCode($params['book_code'] ?? null);
        $query = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')
            ->tap(static fn ($q) => CompanyQueryScope::applyColumn($q, 'journal_entries.company_id', $companyId))
            ->tap(static fn ($q) => BookQueryScope::apply($q, 'journal_entries.book_code', $companyId, $bookCode))
            ->when(isset($params['account_id']), static fn ($q) => $q->where('journal_entry_lines.account_id', (int) $params['account_id']))
            ->when(isset($params['branch_id']), static fn ($q) => $q->where('journal_entry_lines.branch_id', (int) $params['branch_id']))
            ->when(isset($params['start_date']), static fn ($q) => $q->where('journal_entries.entry_date', '>=', $params['start_date']))
            ->when(isset($params['end_date']), static fn ($q) => $q->where('journal_entries.entry_date', '<=', $params['end_date']));

        if (isset($params['cursor_date'], $params['cursor_entry_id'], $params['cursor_line_id'])) {
            $cd = $params['cursor_date'];
            $ce = (int) $params['cursor_entry_id'];
            $cl = (int) $params['cursor_line_id'];
            $query->where(function ($outer) use ($cd, $ce, $cl): void {
                $outer->where('journal_entries.entry_date', '>', $cd)
                    ->orWhere(function ($sameDate) use ($cd, $ce): void {
                        $sameDate->where('journal_entries.entry_date', '=', $cd)->where('journal_entries.id', '>', $ce);
                    })
                    ->orWhere(function ($sameEntry) use ($cd, $ce, $cl): void {
                        $sameEntry->where('journal_entries.entry_date', '=', $cd)
                            ->where('journal_entries.id', '=', $ce)
                            ->where('journal_entry_lines.id', '>', $cl);
                    });
            });
        }

        return $query->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_entry_lines.id');
    };

    $referencePage = static function (array $params) use ($referenceQuery): array {
        $perPage = (int) $params['per_page'];
        $columns = [
            'journal_entry_lines.id as line_id',
            'journal_entry_lines.journal_entry_id as entry_id',
            'journal_entry_lines.account_id',
            'journal_entry_lines.branch_id',
            'journal_entry_lines.department_id',
            'journal_entry_lines.debit',
            'journal_entry_lines.credit',
            'journal_entry_lines.memo',
            'journal_entries.entry_number',
            'journal_entries.entry_date',
            'journal_entries.status',
            'journal_entries.book_code',
            'journal_entries.description',
        ];
        $rows = $referenceQuery($params)->limit($perPage + 1)->get($columns);
        $hasMore = $rows->count() > $perPage;
        if ($hasMore) {
            $rows = $rows->slice(0, $perPage)->values();
        }
        $last = $rows->last();

        return [
            'data' => $rows->map(static fn (object $row): array => [
                'id' => (int) $row->line_id,
                'journal_entry_id' => (int) $row->entry_id,
                'entry_number' => $row->entry_number,
                'entry_date' => (string) $row->entry_date,
                'status' => $row->status,
                'book_code' => $row->book_code,
                'description' => $row->description,
                'account_id' => (int) $row->account_id,
                'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
                'department_id' => $row->department_id !== null ? (int) $row->department_id : null,
                'debit' => (string) $row->debit,
                'credit' => (string) $row->credit,
                'memo' => $row->memo,
            ])->values()->all(),
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $last !== null ? [
                    'cursor_date' => (string) $last->entry_date,
                    'cursor_entry_id' => (int) $last->entry_id,
                    'cursor_line_id' => (int) $last->line_id,
                ] : null,
            ],
        ];
    };

    $filterSets = [
        [],
        ['book_code' => 'IFRS'],
        ['account_id' => $expense->id],
        ['branch_id' => $branchB->id],
        ['account_id' => $revenue->id, 'branch_id' => $branchB->id],
        ['start_date' => '2026-04-10', 'end_date' => '2026-04-11'],
    ];

    foreach ($filterSets as $filters) {
        foreach ([5, 25, 100] as $perPage) {
            $cursor = null;
            $seenIds = [];
            $pages = 0;
            do {
                $queryParams = array_merge($filters, ['per_page' => $perPage], $cursor ?? []);
                $ref = $referencePage($queryParams);
                $response = getJson('/api/gl-scale/journal-lines?' . http_build_query($queryParams))->assertOk();

                expect($response->json('data'))->toBe($ref['data'])
                    ->and($response->json('meta'))->toBe($ref['meta']);

                foreach ($response->json('data') as $row) {
                    $seenIds[] = (int) $row['id'];
                }

                $cursor = $response->json('meta.next_cursor');
                $pages++;
            } while ($cursor !== null && $pages < 200);

            expect($pages)->toBeLessThan(200);
            expect($seenIds)->toBe(array_values(array_unique($seenIds)));

            $allRefIds = $referenceQuery(array_merge($filters, ['per_page' => $perPage]))
                ->get(['journal_entry_lines.id as line_id'])
                ->pluck('line_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            expect($seenIds)->toBe($allRefIds);
        }
    }

    // Cursor eksplisit: tepat di tengah entry 5 baris, dan di baris terakhir entry sebelum entry lain bertanggal sama.
    $fiveLineEntries = array_values(array_filter($entries, fn (JournalEntry $e): bool => JournalEntryLine::where('journal_entry_id', $e->id)->count() === 5 && $e->fresh()->company_id !== null));
    $targetEntry = $fiveLineEntries[0];
    $lineIds = JournalEntryLine::where('journal_entry_id', $targetEntry->id)->orderBy('id')->pluck('id')->all();
    $targetDate = $targetEntry->entry_date->toDateString();

    foreach ([$lineIds[1], $lineIds[4]] as $lineId) {
        $params = [
            'per_page' => 5,
            'cursor_date' => $targetDate,
            'cursor_entry_id' => (int) $targetEntry->id,
            'cursor_line_id' => (int) $lineId,
        ];
        $response = getJson('/api/gl-scale/journal-lines?' . http_build_query($params))->assertOk();
        $ref = $referencePage($params);
        expect($response->json('data'))->toBe($ref['data'])
            ->and($response->json('meta'))->toBe($ref['meta']);
    }
});
