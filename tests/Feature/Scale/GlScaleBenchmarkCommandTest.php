<?php

use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AccountingBook;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Services\Accounting\GlPeriodicBalanceRollupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class)->group('general-ledger');

function glScale1694DefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

function glScale1694FiscalYear(int $year = 2026): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
}

function glScale1694Account(string $code, string $type, string $normalBalance): Account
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
function glScale1694JournalEntry(
    Company $company,
    FiscalYear $fiscalYear,
    string $entryNumber,
    string $entryDate,
    string $bookCode,
    array $lines,
    string $journalType = 'general',
): JournalEntry {
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'book_code' => $bookCode,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_number' => $entryNumber,
        'entry_date' => $entryDate,
        'status' => 'posted',
        'journal_type' => $journalType,
    ]);

    foreach ($lines as [$account, $debit, $credit]) {
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    return $entry;
}

function glScale1694ClosedMonth(
    Company $company,
    FiscalYear $fiscalYear,
    string $bookCode,
    int $year,
    int $month,
    ?Account $retainedEarnings = null,
): PeriodClosing {
    return PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'book_code' => $bookCode,
        'fiscal_year_id' => $fiscalYear->id,
        'period_year' => $year,
        'period_month' => $month,
        'closing_type' => 'monthly',
        'status' => 'closed',
        'closed_at' => now()->subMinute(),
        'retained_earnings_account_id' => $retainedEarnings?->id,
    ]);
}

/**
 * @return array{company: Company, fiscalYear: FiscalYear, cash: Account, revenue: Account, retained: Account}
 */
function glScale1694SeedMultiBookClosedPeriod(): array
{
    $company = glScale1694DefaultCompany();
    $fiscalYear = glScale1694FiscalYear();
    $cash = glScale1694Account('1010', 'asset', 'debit');
    $revenue = glScale1694Account('4010', 'revenue', 'credit');
    $retained = glScale1694Account('3010', 'equity', 'credit');

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    glScale1694JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000501',
        '2026-01-10',
        'STATUTORY',
        [[$cash, '1000.00', '0.00'], [$revenue, '0.00', '1000.00']],
    );

    glScale1694JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000502',
        '2026-01-15',
        'IFRS',
        [[$cash, '250.00', '0.00'], [$revenue, '0.00', '250.00']],
    );

    glScale1694JournalEntry(
        $company,
        $fiscalYear,
        'CL-900-20260131000000-DEF',
        '2026-01-31',
        'STATUTORY',
        [[$revenue, '1000.00', '0.00'], [$retained, '0.00', '1000.00']],
        'closing',
    );

    glScale1694JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000503',
        '2026-02-10',
        'STATUTORY',
        [[$cash, '300.00', '0.00'], [$revenue, '0.00', '300.00']],
    );

    glScale1694JournalEntry(
        $company,
        $fiscalYear,
        'JV-2026-000504',
        '2026-02-20',
        'IFRS',
        [[$cash, '50.00', '0.00'], [$revenue, '0.00', '50.00']],
    );

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        foreach ([1, 2] as $month) {
            glScale1694ClosedMonth($company, $fiscalYear, $bookCode, 2026, $month, $retained);
        }
    }

    $service = app(GlPeriodicBalanceRollupService::class);

    foreach (['STATUTORY', 'IFRS'] as $bookCode) {
        foreach ([1, 2] as $month) {
            $service->rebuildPeriod($company->id, $fiscalYear->id, 2026, $month, $bookCode);
        }
    }

    return [
        'company' => $company,
        'fiscalYear' => $fiscalYear,
        'cash' => $cash,
        'revenue' => $revenue,
        'retained' => $retained,
    ];
}

test('erp:scale-benchmark verifies indexes, rollup parity, and memory budget with JSON output', function () {
    $seed = glScale1694SeedMultiBookClosedPeriod();

    $exitCode = Artisan::call('erp:scale-benchmark', [
        '--fiscal-year-id' => (string) $seed['fiscalYear']->id,
        '--json' => true,
    ]);
    $output = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(0)
        ->and($output['company_id'])->toBe($seed['company']->id)
        ->and($output['fiscal_year_id'])->toBe($seed['fiscalYear']->id)
        ->and($output['book_code'])->toBe('STATUTORY')
        ->and($output['indexes_ok'])->toBeTrue()
        ->and($output['parity_ok'])->toBeTrue()
        ->and($output['max_drift'])->toBe('0.00')
        ->and($output['checked_periods'])->toBe(2)
        ->and($output['memory_ok'])->toBeTrue()
        ->and($output['peak_delta_mb'])->toBeLessThan(64)
        ->and($output['streamed_rows'])->toBeGreaterThan(0)
        ->and($output['status'])->toBe('ok');
});

test('erp:scale-benchmark fails with parity drift when rollup totals are tampered', function () {
    $seed = glScale1694SeedMultiBookClosedPeriod();

    $balance = AccountBalance::query()
        ->where('company_id', $seed['company']->id)
        ->where('book_code', 'STATUTORY')
        ->where('account_id', $seed['cash']->id)
        ->where('fiscal_year_id', $seed['fiscalYear']->id)
        ->where('period_year', 2026)
        ->where('period_month', 1)
        ->firstOrFail();

    $balance->update([
        'debit_total' => bcadd((string) $balance->debit_total, '10.00', 2),
        'last_recalculated_at' => now()->addMinute(),
    ]);

    $exitCode = Artisan::call('erp:scale-benchmark', [
        '--fiscal-year-id' => (string) $seed['fiscalYear']->id,
        '--json' => true,
    ]);
    $output = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($exitCode)->toBe(1)
        ->and($output['parity_ok'])->toBeFalse()
        ->and($output['max_drift'])->toBe('10.00')
        ->and($output['status'])->toBe('failed')
        ->and($output['indexes_ok'])->toBeTrue()
        ->and($output['memory_ok'])->toBeTrue();
});

test('erp:scale-benchmark enforces memory cap and renders human-readable table output', function () {
    $seed = glScale1694SeedMultiBookClosedPeriod();

    $humanExit = Artisan::call('erp:scale-benchmark', [
        '--company-id' => (string) $seed['company']->id,
        '--fiscal-year-id' => (string) $seed['fiscalYear']->id,
    ]);
    $humanOutput = Artisan::output();

    expect($humanExit)->toBe(0)
        ->and($humanOutput)->toContain('Covering indexes')
        ->and($humanOutput)->toContain('Rollup parity')
        ->and($humanOutput)->toContain('Keyset streaming memory')
        ->and($humanOutput)->toContain('Status: OK');

    $capExit = Artisan::call('erp:scale-benchmark', [
        '--company-id' => (string) $seed['company']->id,
        '--fiscal-year-id' => (string) $seed['fiscalYear']->id,
        '--memory-cap-mb' => '0',
        '--json' => true,
    ]);
    $capOutput = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($capExit)->toBe(1)
        ->and($capOutput['memory_ok'])->toBeFalse()
        ->and($capOutput['status'])->toBe('failed');

    $capHumanExit = Artisan::call('erp:scale-benchmark', [
        '--company-id' => (string) $seed['company']->id,
        '--fiscal-year-id' => (string) $seed['fiscalYear']->id,
        '--memory-cap-mb' => '0',
    ]);
    $capHumanOutput = Artisan::output();

    expect($capHumanExit)->toBe(1)
        ->and($capHumanOutput)->toContain('FAIL')
        ->and($capHumanOutput)->toContain('Status: FAILED');
});
