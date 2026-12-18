<?php

use App\Actions\AccountBalances\RecalculateAccountBalancesAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\JournalEntries\UpdateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\PeriodClosings\ClosePeriodAction;
use App\Actions\PeriodClosings\ReopenPeriodAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\AccountingBook;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Services\Consolidation\ConsolidationLedgerReader;
use App\Services\FinancialReportService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('accounting-books');

function mbrcCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

/**
 * @return array{company: Company, fiscalYear: FiscalYear, coa: CoaVersion, accounts: array<string, Account>}
 */
function mbrcWorld(): array
{
    $company = mbrcCompany();

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_TAX,
        'name' => 'Tax Ledger',
        'standard' => 'TAX_ID',
        'ledger_mode' => AccountingBook::MODE_STANDALONE,
        'base_book_code' => null,
        'is_active' => true,
    ]);

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $definitions = [
        '11110' => ['Cash in Banks', 'asset', 'current_asset', 'debit', true],
        '12500' => ['Right-of-Use Asset', 'asset', 'non_current_asset', 'debit', false],
        '12510' => ['Accumulated Depreciation - ROU Asset', 'asset', 'non_current_asset', 'credit', false],
        '22500' => ['Lease Liability', 'liability', 'non_current_liability', 'credit', false],
        '32000' => ['Retained Earnings', 'equity', null, 'credit', false],
        '41000' => ['Sales Revenue', 'revenue', null, 'credit', false],
        '51000' => ['Lease Depreciation Expense', 'expense', null, 'debit', false],
        '52000' => ['Operating Expense', 'expense', null, 'debit', false],
    ];

    $accounts = [];
    foreach ($definitions as $code => [$name, $type, $subType, $normalBalance, $isCashFlow]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normalBalance,
            'level' => 3,
            'is_active' => true,
            'is_cash_flow' => $isCashFlow,
        ]);
    }

    return [
        'company' => $company,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
    ];
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<int, array{0: Account, 1: float|int|string, 2: float|int|string}>  $lines
 */
function mbrcPost(array $ctx, string $date, array $lines, string $bookCode = 'STATUTORY', string $status = 'posted', ?string $reference = null): JournalEntry
{
    return app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'reference' => $reference,
        'description' => 'Multi-book test ' . $bookCode,
        'status' => $status,
        'book_code' => $bookCode,
        'lines' => array_map(fn (array $line): array => [
            'account_id' => $line[0]->id,
            'debit' => $line[1],
            'credit' => $line[2],
            'memo' => 'fixture',
        ], $lines),
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<int, array{0: Account, 1: float|int|string, 2: float|int|string}>  $lines
 * @return array<string, mixed>
 */
function mbrcPostLines(array $ctx, array $lines): array
{
    return array_map(fn (array $line): array => [
        'account_id' => $line[0]->id,
        'debit' => $line[1],
        'credit' => $line[2],
        'memo' => 'fixture',
    ], $lines);
}

function mbrcTrialBalanceRow(array $rows, string $code): ?array
{
    return collect($rows)->firstWhere('code', $code);
}

/**
 * @param  array<int, array<string, mixed>>  $lines
 */
function mbrcLedgerRow(array $lines, string $code): ?array
{
    return collect($lines)->firstWhere('code', $code);
}

test('laporan STATUTORY dan ConsolidationLedgerReader tidak tercemar jurnal IFRS maupun TAX', function () {
    $ctx = mbrcWorld();
    $companyId = $ctx['company']->id;
    $fyId = $ctx['fiscalYear']->id;
    $accounts = $ctx['accounts'];
    $reports = app(FinancialReportService::class);
    $reader = app(ConsolidationLedgerReader::class);

    mbrcPost($ctx, '2026-03-10', [[$accounts['11110'], 1000, 0], [$accounts['41000'], 0, 1000]], 'STATUTORY');
    mbrcPost($ctx, '2026-03-11', [[$accounts['12500'], 400, 0], [$accounts['11110'], 0, 400]], 'STATUTORY');
    mbrcPost($ctx, '2026-03-12', [[$accounts['11110'], 300, 0], [$accounts['22500'], 0, 300]], 'STATUTORY');
    mbrcPost($ctx, '2026-03-13', [[$accounts['51000'], 150, 0], [$accounts['11110'], 0, 150]], 'STATUTORY');

    $snapshot = fn (): array => [
        'trial_balance' => $reports->getTrialBalance($fyId, null, $companyId, 'STATUTORY'),
        'trial_balance_totals' => $reports->getTrialBalanceTotals($fyId, null, $companyId, 'STATUTORY'),
        'balance_sheet' => $reports->getBalanceSheet($fyId, null, null, $companyId, 'STATUTORY'),
        'income_statement' => $reports->getIncomeStatement($fyId, null, null, null, false, $companyId, 'STATUTORY'),
        'cash_flow' => $reports->getCashFlow($fyId, null, $companyId, 'STATUTORY'),
        'cash_flow_totals' => $reports->getCashFlowTotals($fyId, null, null, $companyId, 'STATUTORY'),
        'cash_net_change' => $reports->getCashNetChange($fyId, null, $companyId, 'STATUTORY'),
        'cash_flow_activities' => $reports->getCashFlowActivityTotals($fyId, null, $companyId, 'STATUTORY'),
        'opening_cash' => $reports->getOpeningCashBalance($fyId, null, $companyId, 'STATUTORY'),
        'monthly_trends' => $reports->getMonthlyTrends($fyId, null, $companyId, 'STATUTORY'),
        'ledger' => $reader->read($companyId, $ctx['fiscalYear'], Carbon::parse('2026-12-31'), 'STATUTORY'),
    ];

    $before = $snapshot();

    expect($reports->getCashFlowTotals($fyId, null, null, $companyId, 'STATUTORY'))->toMatchArray([
        'net_change' => 750.0,
        'operating_cash_flow' => 850.0,
        'investing_cash_flow' => -400.0,
        'financing_cash_flow' => 300.0,
    ]);
    expect($reports->getIncomeStatement($fyId, null, null, null, false, $companyId, 'STATUTORY')['totals']['net_income'])->toBe(850.0);

    // IFRS extension: aset hak-guna/liabilitas sewa + beban penyusutan delta.
    $ifrsAsset = mbrcPost($ctx, '2026-03-14', [[$accounts['12500'], 200, 0], [$accounts['22500'], 0, 200]], 'IFRS');
    $ifrsExpense = mbrcPost($ctx, '2026-03-15', [[$accounts['51000'], 60, 0], [$accounts['11110'], 0, 60]], 'IFRS');

    // TAX standalone: hanya buku TAX, tidak boleh bocor ke STATUTORY/IFRS.
    $taxEntry = mbrcPost($ctx, '2026-03-16', [[$accounts['11110'], 90, 0], [$accounts['41000'], 0, 90]], 'TAX');

    expect($ifrsAsset->book_code)->toBe('IFRS')
        ->and($ifrsAsset->entry_number)->toStartWith('IFRS-JV-2026-')
        ->and($ifrsExpense->book_code)->toBe('IFRS')
        ->and($taxEntry->book_code)->toBe('TAX')
        ->and($taxEntry->entry_number)->toStartWith('TAX-JV-2026-')
        ->and($ifrsAsset->entry_number)->not->toBe($ifrsExpense->entry_number);

    $after = $snapshot();
    expect($after)->toBe($before);

    // Laporan STATUTORY tetap murni.
    $statTb = $reports->getTrialBalance($fyId, null, $companyId, 'STATUTORY');
    expect((float) mbrcTrialBalanceRow($statTb, '11110')['debit'])->toBe(750.0)
        ->and((float) mbrcTrialBalanceRow($statTb, '12500')['debit'])->toBe(400.0)
        ->and((float) mbrcTrialBalanceRow($statTb, '51000')['debit'])->toBe(150.0);

    $statIncome = $reports->getIncomeStatement($fyId, null, null, null, false, $companyId, 'STATUTORY');
    expect($statIncome['totals']['revenue'])->toBe(1000.0)
        ->and($statIncome['totals']['expense'])->toBe(150.0)
        ->and($statIncome['totals']['net_income'])->toBe(850.0);

    $statBalance = $reports->getBalanceSheet($fyId, null, null, $companyId, 'STATUTORY');
    expect($statBalance['totals']['assets'])->toBe(1150.0)
        ->and($statBalance['totals']['liabilities'])->toBe(300.0)
        ->and($statBalance['totals']['equity'])->toBe(850.0);

    // Laporan IFRS = STATUTORY + delta IFRS.
    $ifrsTb = $reports->getTrialBalance($fyId, null, $companyId, 'IFRS');
    expect((float) mbrcTrialBalanceRow($ifrsTb, '11110')['debit'])->toBe(690.0)
        ->and((float) mbrcTrialBalanceRow($ifrsTb, '12500')['debit'])->toBe(600.0)
        ->and((float) mbrcTrialBalanceRow($ifrsTb, '51000')['debit'])->toBe(210.0);

    $ifrsIncome = $reports->getIncomeStatement($fyId, null, null, null, false, $companyId, 'IFRS');
    expect($ifrsIncome['totals']['revenue'])->toBe(1000.0)
        ->and($ifrsIncome['totals']['expense'])->toBe(210.0)
        ->and($ifrsIncome['totals']['net_income'])->toBe(790.0);

    $ifrsBalance = $reports->getBalanceSheet($fyId, null, null, $companyId, 'IFRS');
    expect($ifrsBalance['totals']['assets'])->toBe(1290.0)
        ->and($ifrsBalance['totals']['liabilities'])->toBe(500.0)
        ->and($ifrsBalance['totals']['equity'])->toBe(790.0);

    $ifrsCashTotals = $reports->getCashFlowTotals($fyId, null, null, $companyId, 'IFRS');
    expect($ifrsCashTotals['net_change'])->toBe(690.0)
        ->and($ifrsCashTotals['operating_cash_flow'])->toBe(790.0)
        ->and($ifrsCashTotals['investing_cash_flow'])->toBe(-400.0)
        ->and($ifrsCashTotals['financing_cash_flow'])->toBe(300.0);

    // ConsolidationLedgerReader: STATUTORY murni, IFRS akumulasi STATUTORY + IFRS, TAX standalone.
    $ifrsLedger = $reader->read($companyId, $ctx['fiscalYear'], Carbon::parse('2026-12-31'), 'IFRS');
    expect((float) mbrcLedgerRow($ifrsLedger, '11110')['debit'])->toBe(1300.0)
        ->and((float) mbrcLedgerRow($ifrsLedger, '11110')['credit'])->toBe(610.0)
        ->and((float) mbrcLedgerRow($ifrsLedger, '12500')['debit'])->toBe(600.0)
        ->and((float) mbrcLedgerRow($ifrsLedger, '22500')['credit'])->toBe(500.0)
        ->and((float) mbrcLedgerRow($ifrsLedger, '51000')['debit'])->toBe(210.0);

    $statLedger = $reader->read($companyId, $ctx['fiscalYear'], Carbon::parse('2026-12-31'), 'STATUTORY');
    expect((float) mbrcLedgerRow($statLedger, '11110')['debit'])->toBe(1300.0)
        ->and((float) mbrcLedgerRow($statLedger, '11110')['credit'])->toBe(550.0)
        ->and((float) mbrcLedgerRow($statLedger, '12500')['debit'])->toBe(400.0)
        ->and((float) mbrcLedgerRow($statLedger, '51000')['debit'])->toBe(150.0);

    $taxLedger = $reader->read($companyId, $ctx['fiscalYear'], Carbon::parse('2026-12-31'), 'TAX');
    expect($taxLedger)->toHaveCount(2)
        ->and((float) mbrcLedgerRow($taxLedger, '11110')['debit'])->toBe(90.0)
        ->and((float) mbrcLedgerRow($taxLedger, '41000')['credit'])->toBe(90.0);
});

test('ConsolidationLedgerReader menerapkan OPENING-FY per lapisan buku', function () {
    $company = mbrcCompany();

    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    $fy1 = FiscalYear::factory()->create([
        'name' => 'FY 2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $fy2 = FiscalYear::factory()->create([
        'name' => 'FY 2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);

    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fy1->id,
        'status' => 'active',
    ]);

    $definitions = [
        '11110' => ['Cash in Banks', 'asset', 'current_asset', 'debit', true],
        '12500' => ['Right-of-Use Asset', 'asset', 'non_current_asset', 'debit', false],
        '22500' => ['Lease Liability', 'liability', 'non_current_liability', 'credit', false],
        '32000' => ['Retained Earnings', 'equity', null, 'credit', false],
        '41000' => ['Sales Revenue', 'revenue', null, 'credit', false],
        '51000' => ['Lease Depreciation Expense', 'expense', null, 'debit', false],
    ];

    $accounts = [];
    foreach ($definitions as $code => [$name, $type, $subType, $normalBalance, $isCashFlow]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normalBalance,
            'level' => 3,
            'is_active' => true,
            'is_cash_flow' => $isCashFlow,
        ]);
    }

    $ctx = [
        'company' => $company,
        'coa' => $coa,
        'accounts' => $accounts,
    ];

    mbrcPost($ctx, '2026-06-01', [[$accounts['11110'], 1000, 0], [$accounts['41000'], 0, 1000]], 'STATUTORY');
    mbrcPost($ctx, '2026-06-15', [[$accounts['12500'], 500, 0], [$accounts['22500'], 0, 500]], 'IFRS');
    mbrcPost($ctx, '2026-06-20', [[$accounts['51000'], 100, 0], [$accounts['11110'], 0, 100]], 'IFRS');

    // Carry-forward STATUTORY FY2 ada; IFRS belum punya carry-forward.
    mbrcPost(
        $ctx,
        '2027-01-01',
        [[$accounts['11110'], 1000, 0], [$accounts['32000'], 0, 1000]],
        'STATUTORY',
        'posted',
        'OPENING-FY-' . $fy2->id,
    );

    $reader = app(ConsolidationLedgerReader::class);

    $statutory = $reader->read($company->id, $fy2, Carbon::parse('2027-12-31'), 'STATUTORY');
    expect($statutory)->toHaveCount(2)
        ->and((float) mbrcLedgerRow($statutory, '11110')['debit'])->toBe(1000.0)
        ->and((float) mbrcLedgerRow($statutory, '32000')['credit'])->toBe(1000.0)
        ->and(mbrcLedgerRow($statutory, '41000'))->toBeNull();

    $ifrs = $reader->read($company->id, $fy2, Carbon::parse('2027-12-31'), 'IFRS');
    expect((float) mbrcLedgerRow($ifrs, '12500')['debit'])->toBe(500.0)
        ->and((float) mbrcLedgerRow($ifrs, '22500')['credit'])->toBe(500.0)
        ->and((float) mbrcLedgerRow($ifrs, '11110')['debit'])->toBe(1000.0)
        ->and((float) mbrcLedgerRow($ifrs, '11110')['credit'])->toBe(100.0)
        ->and((float) mbrcLedgerRow($ifrs, '32000')['credit'])->toBe(1000.0)
        ->and((float) mbrcLedgerRow($ifrs, 'PRIOR-RE')['debit'])->toBe(100.0)
        ->and(mbrcLedgerRow($ifrs, '41000'))->toBeNull();
});

test('kunci periode lintas buku: STATUTORY dan extension saling mengunci sesuai arah', function () {
    $ctx = mbrcWorld();
    $company = $ctx['company'];
    $fy = $ctx['fiscalYear'];
    $accounts = $ctx['accounts'];
    $guard = app(AssertPeriodOpenForPostingAction::class);

    $statutoryClosing = PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fy->id,
        'period_month' => 3,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'draft',
        'book_code' => 'STATUTORY',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);
    $ifrsClosing = PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fy->id,
        'period_month' => 3,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'draft',
        'book_code' => 'IFRS',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);

    // Extension tidak boleh ditutup sebelum buku dasarnya (STATUTORY) ditutup.
    $rejected = null;
    try {
        app(ClosePeriodAction::class)->execute($ifrsClosing);
    } catch (ApiErrorException $exception) {
        $rejected = $exception;
    }
    expect($rejected)->toBeInstanceOf(ApiErrorException::class)
        ->and($rejected->getStatusCode())->toBe(422)
        ->and($rejected->errorCode)->toBe('period_closing.base_leading_book_not_closed');

    $closedStatutory = app(ClosePeriodAction::class)->execute($statutoryClosing);
    expect($closedStatutory->status)->toBe('closed')
        ->and($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'STATUTORY'))->toBeTrue()
        ->and($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'IFRS'))->toBeFalse()
        ->and($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'TAX'))->toBeFalse();

    // STATUTORY closed: penyesuaian delta IFRS dan TAX standalone tetap boleh diposting.
    $ifrsAdjustment = mbrcPost($ctx, '2026-03-15', [[$accounts['51000'], 25, 0], [$accounts['11110'], 0, 25]], 'IFRS');
    $taxAdjustment = mbrcPost($ctx, '2026-03-15', [[$accounts['11110'], 10, 0], [$accounts['41000'], 0, 10]], 'TAX');
    expect($ifrsAdjustment->book_code)->toBe('IFRS')
        ->and($taxAdjustment->book_code)->toBe('TAX');

    $closedIfrs = app(ClosePeriodAction::class)->execute($ifrsClosing->refresh());
    expect($closedIfrs->status)->toBe('closed')
        ->and($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'TAX'))->toBeFalse();

    // Tutup IFRS mengunci posting ke STATUTORY (termasuk setelah STATUTORY dibuka kembali).
    app(ReopenPeriodAction::class)->execute($closedStatutory->refresh());
    expect($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'STATUTORY'))->toBeTrue();
    expect(fn () => mbrcPost($ctx, '2026-03-16', [[$accounts['11110'], 5, 0], [$accounts['41000'], 0, 5]], 'STATUTORY'))
        ->toThrow(ValidationException::class);

    // Setelah IFRS juga dibuka kembali, posting STATUTORY kembali diterima.
    app(ReopenPeriodAction::class)->execute($closedIfrs->refresh());
    expect($guard->isLocked($fy->id, Carbon::parse('2026-03-15'), $company->id, null, 'STATUTORY'))->toBeFalse();
    $statutoryEntry = mbrcPost($ctx, '2026-03-16', [[$accounts['11110'], 5, 0], [$accounts['41000'], 0, 5]], 'STATUTORY');
    expect($statutoryEntry->book_code)->toBe('STATUTORY');
});

test('UpdateJournalEntryAction menolak ubah book_code dan memakai buku jurnal untuk guard periode', function () {
    $ctx = mbrcWorld();
    $company = $ctx['company'];
    $fy = $ctx['fiscalYear'];
    $accounts = $ctx['accounts'];

    $ifrsDraft = mbrcPost(
        $ctx,
        '2026-04-10',
        [[$accounts['51000'], 25, 0], [$accounts['11110'], 0, 25]],
        'IFRS',
        'draft',
    );
    $statutoryDraft = mbrcPost(
        $ctx,
        '2026-04-11',
        [[$accounts['51000'], 15, 0], [$accounts['11110'], 0, 15]],
        'STATUTORY',
        'draft',
    );

    PeriodClosing::factory()->closed()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fy->id,
        'period_month' => 4,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'book_code' => 'STATUTORY',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);

    // STATUTORY closed tidak mengunci update draft IFRS (IFRS sendiri masih terbuka).
    $updated = app(UpdateJournalEntryAction::class)->execute($ifrsDraft, [
        'entry_date' => '2026-04-12',
        'description' => 'IFRS draft updated',
        'book_code' => ' ifrs ',
        'lines' => mbrcPostLines($ctx, [[$accounts['51000'], 25, 0], [$accounts['11110'], 0, 25]]),
    ]);
    expect($updated->description)->toBe('IFRS draft updated')
        ->and($updated->book_code)->toBe('IFRS');

    $immutable = null;
    try {
        app(UpdateJournalEntryAction::class)->execute($updated, [
            'entry_date' => '2026-04-12',
            'description' => 'try change book',
            'book_code' => 'STATUTORY',
            'lines' => mbrcPostLines($ctx, [[$accounts['51000'], 25, 0], [$accounts['11110'], 0, 25]]),
        ]);
    } catch (ApiErrorException $exception) {
        $immutable = $exception;
    }
    expect($immutable)->toBeInstanceOf(ApiErrorException::class)
        ->and($immutable->getStatusCode())->toBe(422)
        ->and($immutable->errorCode)->toBe('journal_entry.book_code_immutable');

    expect(fn () => app(UpdateJournalEntryAction::class)->execute($statutoryDraft, [
        'entry_date' => '2026-04-13',
        'description' => 'STATUTORY draft in closed period',
        'lines' => mbrcPostLines($ctx, [[$accounts['51000'], 15, 0], [$accounts['11110'], 0, 15]]),
    ]))->toThrow(ValidationException::class);
});

test('tutup tahunan IFRS hanya menutup lapisan IFRS dan pembalikannya tetap di buku IFRS', function () {
    $ctx = mbrcWorld();
    $company = $ctx['company'];
    $fy = $ctx['fiscalYear'];
    $accounts = $ctx['accounts'];

    mbrcPost($ctx, '2026-06-01', [[$accounts['11110'], 1000, 0], [$accounts['41000'], 0, 1000]], 'STATUTORY');
    mbrcPost($ctx, '2026-06-02', [[$accounts['51000'], 300, 0], [$accounts['11110'], 0, 300]], 'STATUTORY');
    mbrcPost($ctx, '2026-06-03', [[$accounts['51000'], 100, 0], [$accounts['11110'], 0, 100]], 'IFRS');

    $statutoryClosing = PeriodClosing::factory()->annual()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fy->id,
        'period_year' => 2026,
        'period_month' => null,
        'status' => 'draft',
        'book_code' => 'STATUTORY',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);
    $closedStatutory = app(ClosePeriodAction::class)->execute($statutoryClosing);
    $statutoryEntry = JournalEntry::query()->findOrFail($closedStatutory->closing_journal_entry_id);

    expect($statutoryEntry->book_code)->toBe('STATUTORY')
        ->and($statutoryEntry->entry_number)->toStartWith('CL-')
        ->and((float) $closedStatutory->net_income)->toBe(700.0);

    $ifrsClosing = PeriodClosing::factory()->annual()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fy->id,
        'period_year' => 2026,
        'period_month' => null,
        'status' => 'draft',
        'book_code' => 'IFRS',
        'retained_earnings_account_id' => $accounts['32000']->id,
    ]);
    $closedIfrs = app(ClosePeriodAction::class)->execute($ifrsClosing);
    $ifrsEntry = JournalEntry::query()->findOrFail($closedIfrs->closing_journal_entry_id);

    expect($ifrsEntry->book_code)->toBe('IFRS')
        ->and($ifrsEntry->entry_number)->toStartWith('IFRS-CL-')
        ->and((float) $closedIfrs->net_income)->toBe(-100.0);

    $ifrsLines = $ifrsEntry->lines()->get();
    expect($ifrsLines)->toHaveCount(2)
        ->and($ifrsLines->where('account_id', $accounts['41000']->id))->toHaveCount(0);

    $expenseLine = $ifrsLines->firstWhere('account_id', $accounts['51000']->id);
    $retainedLine = $ifrsLines->firstWhere('account_id', $accounts['32000']->id);
    expect(round((float) $expenseLine->credit, 2))->toBe(100.0)
        ->and(round((float) $retainedLine->debit, 2))->toBe(100.0);

    app(ReopenPeriodAction::class)->execute($closedIfrs->refresh());

    $reversal = JournalEntry::query()
        ->where('source_type', PeriodClosing::class)
        ->where('source_id', $ifrsClosing->id)
        ->where('id', '!=', $ifrsEntry->id)
        ->firstOrFail();

    expect($reversal->book_code)->toBe('IFRS')
        ->and($reversal->entry_number)->toStartWith('IFRS-')
        ->and($reversal->reference)->toBe('PC-' . $ifrsClosing->id . '-REOPEN')
        ->and($reversal->journal_type)->toBe('closing');

    $reversalLines = $reversal->lines()->get();
    $expenseReversal = $reversalLines->firstWhere('account_id', $accounts['51000']->id);
    $retainedReversal = $reversalLines->firstWhere('account_id', $accounts['32000']->id);
    expect(round((float) $expenseReversal->debit, 2))->toBe(100.0)
        ->and(round((float) $retainedReversal->credit, 2))->toBe(100.0);

    expect(JournalEntry::query()->where('book_code', 'STATUTORY')->where('journal_type', 'closing')->count())->toBe(1)
        ->and(JournalEntry::query()->where('book_code', 'STATUTORY')->where('reference', 'PC-' . $ifrsClosing->id . '-REOPEN')->count())->toBe(0)
        ->and($closedStatutory->refresh()->status)->toBe('closed')
        ->and(JournalEntry::query()
            ->where('source_type', PeriodClosing::class)
            ->where('source_id', $ifrsClosing->id)
            ->where('book_code', 'IFRS')
            ->count())->toBe(2);
});

test('RecalculateAccountBalancesAction menyimpan saldo dan saldo awal per buku', function () {
    $ctx = mbrcWorld();
    $companyId = $ctx['company']->id;
    $fyId = $ctx['fiscalYear']->id;
    $accounts = $ctx['accounts'];

    mbrcPost($ctx, '2026-03-10', [[$accounts['11110'], 1000, 0], [$accounts['41000'], 0, 1000]], 'STATUTORY');
    mbrcPost($ctx, '2026-03-12', [[$accounts['51000'], 50, 0], [$accounts['11110'], 0, 50]], 'IFRS');

    $action = app(RecalculateAccountBalancesAction::class);
    $action->execute($fyId, 3, 2026, $companyId, 'STATUTORY');
    $action->execute($fyId, 3, 2026, $companyId, 'IFRS');

    $statCash = AccountBalance::query()
        ->where('company_id', $companyId)
        ->where('book_code', 'STATUTORY')
        ->where('account_id', $accounts['11110']->id)
        ->where('period_month', 3)
        ->firstOrFail();
    $ifrsCash = AccountBalance::query()
        ->where('company_id', $companyId)
        ->where('book_code', 'IFRS')
        ->where('account_id', $accounts['11110']->id)
        ->where('period_month', 3)
        ->firstOrFail();

    expect((float) $statCash->debit_total)->toBe(1000.0)
        ->and((float) $statCash->credit_total)->toBe(0.0)
        ->and((float) $ifrsCash->debit_total)->toBe(0.0)
        ->and((float) $ifrsCash->credit_total)->toBe(50.0);

    $action->execute($fyId, 4, 2026, $companyId, 'IFRS');
    $ifrsAprilCash = AccountBalance::query()
        ->where('company_id', $companyId)
        ->where('book_code', 'IFRS')
        ->where('account_id', $accounts['11110']->id)
        ->where('period_month', 4)
        ->firstOrFail();

    expect((float) $ifrsAprilCash->opening_balance)->toBe(-50.0);

    $action->execute($fyId, 3, 2026, $companyId, 'IFRS');
    expect(AccountBalance::query()
        ->where('book_code', 'IFRS')
        ->where('account_id', $accounts['11110']->id)
        ->where('period_month', 3)
        ->count())->toBe(1)
        ->and((float) AccountBalance::query()
            ->where('book_code', 'STATUTORY')
            ->where('account_id', $accounts['11110']->id)
            ->where('period_month', 3)
            ->value('debit_total'))->toBe(1000.0);
});

test('CoaSeeder menambahkan akun sewa PSAK 73 secara idempoten', function () {
    $this->seed(CoaSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $rou = Account::query()->where('coa_version_id', $coa->id)->where('code', '12500')->firstOrFail();
    $accumulated = Account::query()->where('coa_version_id', $coa->id)->where('code', '12510')->firstOrFail();
    $lease = Account::query()->where('coa_version_id', $coa->id)->where('code', '22500')->firstOrFail();

    expect($rou->parent->code)->toBe('12000')
        ->and($rou->type)->toBe('asset')
        ->and($rou->sub_type)->toBe('non_current_asset')
        ->and($rou->normal_balance)->toBe('debit')
        ->and($accumulated->parent->code)->toBe('12000')
        ->and($accumulated->type)->toBe('asset')
        ->and($accumulated->normal_balance)->toBe('credit')
        ->and($lease->parent->code)->toBe('21000')
        ->and($lease->type)->toBe('liability')
        ->and($lease->normal_balance)->toBe('credit');

    $accountCount = Account::query()->where('coa_version_id', $coa->id)->count();

    $this->seed(CoaSeeder::class);

    expect(Account::query()->where('coa_version_id', $coa->id)->count())->toBe($accountCount)
        ->and(Account::query()->where('coa_version_id', $coa->id)->whereIn('code', ['12500', '12510', '22500'])->count())->toBe(3);
});
