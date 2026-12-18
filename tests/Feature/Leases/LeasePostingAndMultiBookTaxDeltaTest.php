<?php

use App\Actions\Leases\PostLeaseCommencementAction;
use App\Actions\Leases\PostLeasePeriodicAccrualAction;
use App\Actions\Leases\RemeasureLeaseContractAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\LeaseScheduleJournal;
use App\Models\PeriodClosing;
use App\Services\Leases\LeasePresentValueCalculator;
use App\Support\Accounting\BcMath;
use App\Support\Accounting\BookQueryScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('leases');

/**
 * @return array{company: Company, branch: Branch, fiscalYear: FiscalYear, coa: CoaVersion, accounts: array<string, Account>, taxBook: AccountingBook|null}
 */
function leasePostingFixture(bool $withTaxBook = true): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $makeAccount = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $accounts = [
        'rou' => $makeAccount('14000', 'Right-of-Use Asset', 'asset', 'debit'),
        'accum_depr' => $makeAccount('14900', 'Accumulated Depreciation ROU', 'asset', 'credit'),
        'liability' => $makeAccount('24000', 'Lease Liability', 'liability', 'credit'),
        'interest' => $makeAccount('71000', 'Lease Interest Expense', 'expense', 'debit'),
        'depreciation' => $makeAccount('72000', 'ROU Depreciation Expense', 'expense', 'debit'),
        'rent_clearing' => $makeAccount('21000', 'Rent Clearing', 'liability', 'credit'),
        'restoration' => $makeAccount('24500', 'Restoration Provision', 'liability', 'credit'),
        'fiscal_rent' => $makeAccount('73000', 'Fiscal Rent Expense', 'expense', 'debit'),
        'fx' => $makeAccount('81000', 'Realized FX Loss', 'expense', 'debit'),
    ];

    $taxBook = null;
    if ($withTaxBook) {
        $taxBook = AccountingBook::query()->create([
            'company_id' => $company->id,
            'code' => AccountingBook::CODE_TAX,
            'name' => 'Tax Ledger',
            'standard' => 'TAX_ID',
            'ledger_mode' => AccountingBook::MODE_EXTENSION,
            'base_book_code' => AccountingBook::CODE_STATUTORY,
            'is_active' => true,
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'taxBook' => $taxBook,
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leasePostingContractPayload(array $fixture, array $overrides = []): array
{
    $accounts = $fixture['accounts'];

    return array_merge([
        'company_id' => $fixture['company']->id,
        'branch_id' => $fixture['branch']->id,
        'contract_number' => 'SEWA-2027-0001',
        'asset_description' => 'Gudang distribusi Cikarang',
        'currency_code' => 'IDR',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
        'end_date' => '2029-12-31',
        'term_months' => 36,
        'payment_timing' => LeaseContract::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'is_short_term_exempt' => false,
        'is_low_value_exempt' => false,
        'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        'rou_account_id' => $accounts['rou']->id,
        'accum_depr_account_id' => $accounts['accum_depr']->id,
        'liability_account_id' => $accounts['liability']->id,
        'interest_expense_account_id' => $accounts['interest']->id,
        'depreciation_expense_account_id' => $accounts['depreciation']->id,
        'rent_clearing_account_id' => $accounts['rent_clearing']->id,
        'restoration_provision_account_id' => $accounts['restoration']->id,
        'fiscal_rent_expense_account_id' => $accounts['fiscal_rent']->id,
        'status' => LeaseContract::STATUS_DRAFT,
        'version' => 1,
    ], $overrides);
}

/**
 * @param  list<int>  $journalIds
 * @return array<int, string> account_id => net debit (debit - credit)
 */
function leasePostingNetByJournalIds(array $journalIds): array
{
    if ($journalIds === []) {
        return [];
    }

    $totals = [];
    $journals = JournalEntry::query()->whereIn('id', $journalIds)->with('lines')->get();

    foreach ($journals as $journal) {
        foreach ($journal->lines as $line) {
            $accountId = (int) $line->account_id;
            $net = bcsub((string) $line->debit, (string) $line->credit, 2);
            $totals[$accountId] = bcadd($totals[$accountId] ?? '0.00', $net, 2);
        }
    }

    return $totals;
}

/**
 * @param  list<string>  $bookCodes
 * @return array<int, string>
 */
function leasePostingNetByAccount(int $contractId, array $bookCodes): array
{
    $journalIds = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $contractId)
        ->whereIn('book_code', $bookCodes)
        ->pluck('id')
        ->all();

    return leasePostingNetByJournalIds($journalIds);
}

/**
 * @param  list<string>  $bookCodes
 * @return array<int, string>
 */
function leasePostingNetForSchedule(LeaseSchedule $schedule, array $bookCodes): array
{
    $journalIds = LeaseScheduleJournal::query()
        ->where('lease_schedule_id', $schedule->id)
        ->whereIn('book_code', $bookCodes)
        ->pluck('journal_entry_id')
        ->all();

    return leasePostingNetByJournalIds($journalIds);
}

/**
 * @param  list<string>  $bookCodes
 * @return array<int, string>
 */
function leasePostingNetForStage(int $contractId, string $stage, array $bookCodes): array
{
    $journalIds = LeaseScheduleJournal::query()
        ->where('lease_contract_id', $contractId)
        ->where('posting_stage', $stage)
        ->whereIn('book_code', $bookCodes)
        ->pluck('journal_entry_id')
        ->all();

    return leasePostingNetByJournalIds($journalIds);
}

it('posts commencement in STATUTORY and TAX extension books and nets ROU and liability to zero', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'initial_direct_cost' => '5000000.00',
        'restoration_provision' => '2500000.00',
    ]));

    $posted = app(PostLeaseCommencementAction::class)->execute($contract);
    $expected = (new LeasePresentValueCalculator)->calculate([
        'term_months' => 36,
        'payment_timing' => 'arrears',
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '5000000.00',
        'restoration_provision' => '2500000.00',
        'residual_guarantee' => '0.00',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
    ]);

    expect($posted->status)->toBe(LeaseContract::STATUS_ACTIVE)
        ->and($posted->initial_liability_amount)->toBe($expected['initial_liability_amount'])
        ->and($posted->initial_rou_amount)->toBe($expected['initial_rou_amount'])
        ->and($posted->initial_rou_amount)->toBe(bcadd($expected['initial_liability_amount'], '7500000.00', 2))
        ->and($posted->schedules()->count())->toBe(36)
        ->and($posted->schedules()->orderBy('period_number')->first()->due_date->toDateString())->toBe('2027-02-01');

    $journals = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $posted->id)
        ->with('lines')
        ->orderBy('id')
        ->get();
    $statutory = $journals->firstWhere('book_code', 'STATUTORY');
    $tax = $journals->firstWhere('book_code', 'TAX');

    expect($journals)->toHaveCount(2)
        ->and($statutory)->not->toBeNull()
        ->and($tax)->not->toBeNull()
        ->and($statutory->status)->toBe('posted')
        ->and($statutory->journal_type)->toBe('system')
        ->and((int) $statutory->company_id)->toBe($fixture['company']->id)
        ->and((int) $statutory->branch_id)->toBe($fixture['branch']->id)
        ->and($tax->entry_number)->toStartWith('TAX-JV-')
        ->and($statutory->isBalanced())->toBeTrue()
        ->and($tax->isBalanced())->toBeTrue();

    $pivots = LeaseScheduleJournal::query()->where('lease_contract_id', $posted->id)->get();
    expect($pivots)->toHaveCount(2)
        ->and($pivots->pluck('book_code')->sort()->values()->all())->toBe(['STATUTORY', 'TAX'])
        ->and($pivots->every(fn (LeaseScheduleJournal $pivot): bool => $pivot->posting_stage === 'commencement' && $pivot->lease_schedule_id === null))->toBeTrue();

    $statNet = leasePostingNetByAccount($posted->id, ['STATUTORY']);
    expect($statNet[$accounts['rou']->id] ?? '0.00')->toBe($expected['initial_rou_functional'])
        ->and($statNet[$accounts['liability']->id] ?? '0.00')->toBe(bcsub('0', $expected['initial_liability_functional'], 2))
        ->and($statNet[$accounts['rent_clearing']->id] ?? '0.00')->toBe('-5000000.00')
        ->and($statNet[$accounts['restoration']->id] ?? '0.00')->toBe('-2500000.00');

    $scopeQuery = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $posted->id)
        ->where('status', 'posted');
    BookQueryScope::apply($scopeQuery, 'journal_entries.book_code', $fixture['company']->id, 'TAX');
    $scopedIds = $scopeQuery->pluck('id')->all();
    expect($scopedIds)->toHaveCount(2);

    $combined = leasePostingNetByJournalIds($scopedIds);
    expect($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['rent_clearing']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['restoration']->id] ?? '0.00')->toBe('0.00');
});

it('rejects commencement when the commencement period is locked', function () {
    $fixture = leasePostingFixture(false);
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture));

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $fixture['fiscalYear']->id,
        'company_id' => $fixture['company']->id,
        'closing_type' => 'monthly',
        'period_year' => 2027,
        'period_month' => 1,
        'retained_earnings_account_id' => $fixture['accounts']['interest']->id,
    ]);

    $caught = null;
    try {
        app(PostLeaseCommencementAction::class)->execute($contract);
    } catch (ApiErrorException $exception) {
        $caught = $exception;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->errorCode)->toBe('lease.period_locked')
        ->and($caught->getStatusCode())->toBe(422)
        ->and($contract->fresh()->status)->toBe(LeaseContract::STATUS_DRAFT)
        ->and(LeaseSchedule::query()->where('lease_contract_id', $contract->id)->count())->toBe(0);
});

it('posts monthly accrual for arrears with TAX extension delta netting to straight-line rent', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'term_months' => 12,
        'end_date' => '2027-12-31',
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);
    $schedule = $contract->schedules()->orderBy('period_number')->firstOrFail();

    $posted = app(PostLeasePeriodicAccrualAction::class)->execute($schedule);
    $posted->refresh();

    expect($posted->status)->toBe(LeaseSchedule::STATUS_POSTED)
        ->and($contract->fresh()->status)->toBe(LeaseContract::STATUS_ACTIVE);

    $statNet = leasePostingNetForSchedule($posted, ['STATUTORY']);
    $taxNet = leasePostingNetForSchedule($posted, ['TAX']);
    $combined = leasePostingNetForSchedule($posted, ['STATUTORY', 'TAX']);

    expect($statNet[$accounts['interest']->id] ?? '0.00')->toBe((string) $posted->interest_functional)
        ->and($statNet[$accounts['liability']->id] ?? '0.00')->toBe((string) $posted->principal_functional)
        ->and($statNet[$accounts['depreciation']->id] ?? '0.00')->toBe((string) $posted->rou_depreciation_functional)
        ->and($statNet[$accounts['accum_depr']->id] ?? '0.00')->toBe(bcsub('0', (string) $posted->rou_depreciation_functional, 2))
        ->and($statNet[$accounts['rent_clearing']->id] ?? '0.00')->toBe(bcsub('0', (string) $posted->payment_functional, 2))
        ->and($taxNet[$accounts['rent_clearing']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['fiscal_rent']->id] ?? '0.00')->toBe((string) $posted->payment_functional)
        ->and($combined[$accounts['rent_clearing']->id] ?? '0.00')->toBe(bcsub('0', (string) $posted->payment_functional, 2))
        ->and($combined[$accounts['interest']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['depreciation']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['accum_depr']->id] ?? '0.00')->toBe('0.00');

    $pivots = LeaseScheduleJournal::query()->where('lease_schedule_id', $posted->id)->get();
    expect($pivots)->toHaveCount(2)
        ->and($pivots->pluck('book_code')->sort()->values()->all())->toBe(['STATUTORY', 'TAX']);

    $journals = JournalEntry::query()->whereIn('id', $pivots->pluck('journal_entry_id'))->with('lines')->get();
    expect($journals->every(fn (JournalEntry $journal): bool => $journal->isBalanced()))->toBeTrue();
});

it('posts monthly accrual for advance timing with the same multi-book netting', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'term_months' => 12,
        'end_date' => '2027-12-31',
        'payment_timing' => LeaseContract::TIMING_ADVANCE,
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);
    $schedule = $contract->schedules()->orderBy('period_number')->firstOrFail();

    expect($schedule->due_date->toDateString())->toBe('2027-01-01');

    $posted = app(PostLeasePeriodicAccrualAction::class)->execute($schedule);
    $combined = leasePostingNetForSchedule($posted->refresh(), ['STATUTORY', 'TAX']);

    expect($combined[$accounts['fiscal_rent']->id] ?? '0.00')->toBe((string) $posted->payment_functional)
        ->and($combined[$accounts['rent_clearing']->id] ?? '0.00')->toBe(bcsub('0', (string) $posted->payment_functional, 2))
        ->and($combined[$accounts['interest']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['depreciation']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['accum_depr']->id] ?? '0.00')->toBe('0.00');
});

it('posts tax delta with a liability debit when interest exceeds payment', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'term_months' => 1,
        'end_date' => '2027-01-31',
        'status' => LeaseContract::STATUS_ACTIVE,
    ]));
    $schedule = LeaseSchedule::query()->create([
        'lease_contract_id' => $contract->id,
        'company_id' => $fixture['company']->id,
        'contract_version' => 1,
        'period_number' => 1,
        'due_date' => '2027-02-01',
        'opening_liability' => '1000.00',
        'payment_amount' => '100.00',
        'interest_amount' => '150.00',
        'principal_reduction' => '-50.00',
        'closing_liability' => '1050.00',
        'rou_depreciation_amount' => '10.00',
        'closing_rou_nbv' => '90.00',
        'payment_functional' => '100.00',
        'interest_functional' => '150.00',
        'principal_functional' => '-50.00',
        'rou_depreciation_functional' => '10.00',
        'closing_rou_nbv_functional' => '90.00',
        'status' => LeaseSchedule::STATUS_SCHEDULED,
    ]);

    $posted = app(PostLeasePeriodicAccrualAction::class)->execute($schedule);
    $statNet = leasePostingNetForSchedule($posted, ['STATUTORY']);
    $taxNet = leasePostingNetForSchedule($posted, ['TAX']);
    $combined = leasePostingNetForSchedule($posted, ['STATUTORY', 'TAX']);

    expect($statNet[$accounts['interest']->id] ?? '0.00')->toBe('150.00')
        ->and($statNet[$accounts['liability']->id] ?? '0.00')->toBe('-50.00')
        ->and($taxNet[$accounts['liability']->id] ?? '0.00')->toBe('50.00')
        ->and($combined[$accounts['fiscal_rent']->id] ?? '0.00')->toBe('100.00')
        ->and($combined[$accounts['rent_clearing']->id] ?? '0.00')->toBe('-100.00')
        ->and($combined[$accounts['interest']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00')
        ->and($contract->fresh()->status)->toBe(LeaseContract::STATUS_COMPLETED);
});

it('remeasures upward and mirrors the ROU and liability delta in the TAX extension book', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'term_months' => 24,
        'end_date' => '2028-12-31',
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);
    $oldLiability = (string) $contract->initial_liability_functional;

    $updated = app(RemeasureLeaseContractAction::class)->execute($contract, [
        'new_monthly_payment_amount' => '1500000.00',
        'new_annual_ibr_percent' => '10.0000',
        'new_term_months' => 24,
        'remeasurement_date' => '2027-02-01',
        'exchange_rate' => '1.000000',
    ]);

    $expected = (new LeasePresentValueCalculator)->calculate([
        'term_months' => 24,
        'payment_timing' => 'arrears',
        'monthly_payment_amount' => '1500000.00',
        'annual_ibr_percent' => '10.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-02-01',
    ]);
    $delta = bcsub($expected['initial_liability_functional'], $oldLiability, 2);

    expect(bccomp($delta, '0', 2))->toBeGreaterThan(0)
        ->and($updated->version)->toBe(2)
        ->and($updated->monthly_payment_amount)->toBe('1500000.00')
        ->and($updated->annual_ibr_percent)->toBe('10.0000')
        ->and($updated->schedules()->where('contract_version', 1)->where('status', LeaseSchedule::STATUS_SUPERSEDED)->count())->toBe(24)
        ->and($updated->schedules()->where('contract_version', 2)->where('status', LeaseSchedule::STATUS_SCHEDULED)->count())->toBe(24);

    $statRemeasure = leasePostingNetForStage($updated->id, LeaseScheduleJournal::STAGE_REMEASUREMENT, ['STATUTORY']);
    $taxRemeasure = leasePostingNetForStage($updated->id, LeaseScheduleJournal::STAGE_REMEASUREMENT, ['TAX']);

    expect($statRemeasure[$accounts['rou']->id] ?? '0.00')->toBe($delta)
        ->and($statRemeasure[$accounts['liability']->id] ?? '0.00')->toBe(bcsub('0', $delta, 2))
        ->and($taxRemeasure[$accounts['rou']->id] ?? '0.00')->toBe(bcsub('0', $delta, 2))
        ->and($taxRemeasure[$accounts['liability']->id] ?? '0.00')->toBe($delta);

    $combined = leasePostingNetByAccount($updated->id, ['STATUTORY', 'TAX']);
    expect($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00');

    $taxPivot = LeaseScheduleJournal::query()
        ->where('lease_contract_id', $updated->id)
        ->where('posting_stage', LeaseScheduleJournal::STAGE_REMEASUREMENT)
        ->where('book_code', AccountingBook::CODE_TAX)
        ->firstOrFail();
    expect($taxPivot->journalEntry->entry_number)->toStartWith('TAX-JV-');
});

it('clamps a downward remeasurement to zero ROU with a P&L gain and TAX mirror', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'term_months' => 24,
        'end_date' => '2028-12-31',
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);

    $schedules = $contract->schedules()->orderBy('period_number')->get();
    foreach ($schedules->take(6) as $schedule) {
        app(PostLeasePeriodicAccrualAction::class)->execute($schedule);
    }

    $lastPosted = LeaseSchedule::query()
        ->where('lease_contract_id', $contract->id)
        ->where('status', LeaseSchedule::STATUS_POSTED)
        ->orderByDesc('due_date')
        ->firstOrFail();
    $currentRou = (string) $lastPosted->closing_rou_nbv_functional;
    $currentLiability = (string) $lastPosted->closing_liability;

    $expected = (new LeasePresentValueCalculator)->calculate([
        'term_months' => 12,
        'payment_timing' => 'arrears',
        'monthly_payment_amount' => '1000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-08-01',
    ]);
    $absDelta = bcsub($currentLiability, $expected['initial_liability_functional'], 2);
    $expectedRouReduction = bccomp($currentRou, $absDelta, 2) <= 0 ? $currentRou : $absDelta;
    $expectedGain = bcsub($absDelta, $expectedRouReduction, 2);

    expect(bccomp($expectedGain, '0', 2))->toBeGreaterThan(0);

    $updated = app(RemeasureLeaseContractAction::class)->execute($contract, [
        'new_monthly_payment_amount' => '1000.00',
        'new_annual_ibr_percent' => '8.0000',
        'new_term_months' => 12,
        'remeasurement_date' => '2027-08-01',
        'exchange_rate' => '1.000000',
    ]);

    expect($updated->version)->toBe(2)
        ->and($updated->schedules()->where('contract_version', 2)->count())->toBe(12)
        ->and($updated->schedules()->where('status', LeaseSchedule::STATUS_SCHEDULED)->count())->toBe(12);

    $statRemeasure = leasePostingNetForStage($updated->id, LeaseScheduleJournal::STAGE_REMEASUREMENT, ['STATUTORY']);
    $taxRemeasure = leasePostingNetForStage($updated->id, LeaseScheduleJournal::STAGE_REMEASUREMENT, ['TAX']);

    expect($statRemeasure[$accounts['liability']->id] ?? '0.00')->toBe($absDelta)
        ->and($statRemeasure[$accounts['rou']->id] ?? '0.00')->toBe(bcsub('0', $expectedRouReduction, 2))
        ->and($statRemeasure[$accounts['depreciation']->id] ?? '0.00')->toBe(bcsub('0', $expectedGain, 2))
        ->and($taxRemeasure[$accounts['liability']->id] ?? '0.00')->toBe(bcsub('0', $absDelta, 2))
        ->and($taxRemeasure[$accounts['rou']->id] ?? '0.00')->toBe($expectedRouReduction)
        ->and($taxRemeasure[$accounts['depreciation']->id] ?? '0.00')->toBe($expectedGain);

    $statAll = leasePostingNetByAccount($updated->id, ['STATUTORY']);
    $combined = leasePostingNetByAccount($updated->id, ['STATUTORY', 'TAX']);
    $rouNbv = bcadd($statAll[$accounts['rou']->id] ?? '0.00', $statAll[$accounts['accum_depr']->id] ?? '0.00', 2);

    expect(bccomp($statAll[$accounts['rou']->id] ?? '0.00', '0', 2))->toBeGreaterThanOrEqual(0)
        ->and($rouNbv)->toBe('0.00')
        ->and($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['accum_depr']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00');
});

it('keeps ROU depreciation at the historical rate while applying settlement FX to the monetary liability', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $contract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'currency_code' => 'USD',
        'exchange_rate' => '15000.000000',
        'term_months' => 12,
        'end_date' => '2027-12-31',
        'monthly_payment_amount' => '1000.00',
        'annual_ibr_percent' => '6.0000',
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);
    $schedule = $contract->schedules()->orderBy('period_number')->firstOrFail();

    $posted = app(PostLeasePeriodicAccrualAction::class)->execute(
        $schedule,
        '16000.000000',
        $accounts['fx']->id,
    );

    $paymentSettlement = BcMath::round(bcmul((string) $schedule->payment_amount, '16000.000000', 8), 2);
    $interestSettlement = BcMath::round(bcmul((string) $schedule->interest_amount, '16000.000000', 8), 2);
    $fxDifference = BcMath::round(bcmul((string) $schedule->principal_reduction, '1000.000000', 8), 2);

    $statNet = leasePostingNetForSchedule($posted->refresh(), ['STATUTORY']);
    $combined = leasePostingNetForSchedule($posted, ['STATUTORY', 'TAX']);

    expect($statNet[$accounts['depreciation']->id] ?? '0.00')->toBe((string) $schedule->rou_depreciation_functional)
        ->and($statNet[$accounts['accum_depr']->id] ?? '0.00')->toBe(bcsub('0', (string) $schedule->rou_depreciation_functional, 2))
        ->and($statNet[$accounts['interest']->id] ?? '0.00')->toBe($interestSettlement)
        ->and($statNet[$accounts['liability']->id] ?? '0.00')->toBe((string) $schedule->principal_functional)
        ->and($statNet[$accounts['fx']->id] ?? '0.00')->toBe($fxDifference)
        ->and($statNet[$accounts['rent_clearing']->id] ?? '0.00')->toBe(bcsub('0', $paymentSettlement, 2))
        ->and($combined[$accounts['fiscal_rent']->id] ?? '0.00')->toBe($paymentSettlement)
        ->and($combined[$accounts['rent_clearing']->id] ?? '0.00')->toBe(bcsub('0', $paymentSettlement, 2))
        ->and($combined[$accounts['rou']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['liability']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['interest']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['fx']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['depreciation']->id] ?? '0.00')->toBe('0.00')
        ->and($combined[$accounts['accum_depr']->id] ?? '0.00')->toBe('0.00');

    $secondSchedule = $contract->schedules()->where('period_number', 2)->firstOrFail();
    $postedSecond = app(PostLeasePeriodicAccrualAction::class)->execute($secondSchedule, '15500.000000');
    $secondInterestSettlement = BcMath::round(bcmul((string) $secondSchedule->interest_amount, '15500.000000', 8), 2);
    $secondFxDifference = BcMath::round(bcmul((string) $secondSchedule->principal_reduction, '500.000000', 8), 2);
    $secondStatNet = leasePostingNetForSchedule($postedSecond->refresh(), ['STATUTORY']);

    expect($secondStatNet[$accounts['interest']->id] ?? '0.00')->toBe(bcadd($secondInterestSettlement, $secondFxDifference, 2))
        ->and($secondStatNet[$accounts['fx']->id] ?? '0.00')->toBe('0.00');
});

it('rejects exempt capitalization and posts straight-line rent for exempt periodic accrual', function () {
    $fixture = leasePostingFixture(true);
    $accounts = $fixture['accounts'];
    $exempt = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'is_low_value_exempt' => true,
        'term_months' => 6,
        'end_date' => '2027-06-30',
        'monthly_payment_amount' => '500000.00',
        'annual_ibr_percent' => '0.0000',
    ]));

    $caught = null;
    try {
        app(PostLeaseCommencementAction::class)->execute($exempt);
    } catch (ApiErrorException $exception) {
        $caught = $exception;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->errorCode)->toBe('lease.exempt_cannot_capitalize')
        ->and($caught->getStatusCode())->toBe(422);

    $activeExempt = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'contract_number' => 'SEWA-2027-0002',
        'is_short_term_exempt' => true,
        'term_months' => 1,
        'end_date' => '2027-01-31',
        'monthly_payment_amount' => '500000.00',
        'annual_ibr_percent' => '0.0000',
        'status' => LeaseContract::STATUS_ACTIVE,
    ]));
    $schedule = LeaseSchedule::query()->create([
        'lease_contract_id' => $activeExempt->id,
        'company_id' => $fixture['company']->id,
        'contract_version' => 1,
        'period_number' => 1,
        'due_date' => '2027-02-01',
        'opening_liability' => '0.00',
        'payment_amount' => '500000.00',
        'interest_amount' => '0.00',
        'principal_reduction' => '0.00',
        'closing_liability' => '0.00',
        'rou_depreciation_amount' => '0.00',
        'closing_rou_nbv' => '0.00',
        'payment_functional' => '500000.00',
        'interest_functional' => '0.00',
        'principal_functional' => '0.00',
        'rou_depreciation_functional' => '0.00',
        'closing_rou_nbv_functional' => '0.00',
        'status' => LeaseSchedule::STATUS_SCHEDULED,
    ]);

    $posted = app(PostLeasePeriodicAccrualAction::class)->execute($schedule);
    $statNet = leasePostingNetForSchedule($posted->refresh(), ['STATUTORY']);

    expect($posted->status)->toBe(LeaseSchedule::STATUS_POSTED)
        ->and($activeExempt->fresh()->status)->toBe(LeaseContract::STATUS_COMPLETED)
        ->and($statNet[$accounts['fiscal_rent']->id] ?? '0.00')->toBe('500000.00')
        ->and($statNet[$accounts['rent_clearing']->id] ?? '0.00')->toBe('-500000.00')
        ->and(LeaseScheduleJournal::query()->where('lease_schedule_id', $posted->id)->count())->toBe(1)
        ->and(LeaseScheduleJournal::query()->where('lease_schedule_id', $posted->id)->where('book_code', AccountingBook::CODE_TAX)->exists())->toBeFalse();
});

it('exposes lease CRUD, posting endpoints, ULID routing, permission guards, and cross-company 403', function () {
    $fixture = leasePostingFixture(true);
    $user = createTestUserWithPermissions([
        'lease',
        'lease.create',
        'lease.edit',
        'lease.delete',
        'lease.post',
        'lease.remeasure',
    ]);
    Sanctum::actingAs($user, ['*']);

    $payload = leasePostingContractPayload($fixture);
    unset($payload['company_id'], $payload['status'], $payload['version']);

    $created = postJson('/api/leases', $payload)->assertCreated();
    $ulid = (string) $created->json('data.ulid');

    expect(strlen($ulid))->toBe(26)
        ->and($created->json('data.status'))->toBe(LeaseContract::STATUS_DRAFT)
        ->and($created->json('data.initial_liability_amount'))->not->toBe('0.00');

    getJson('/api/leases')->assertOk()->assertJsonPath('data.0.ulid', $ulid);
    getJson('/api/leases/' . $ulid)->assertOk()->assertJsonPath('data.ulid', $ulid);
    getJson('/api/leases/' . $created->json('data.id'))->assertNotFound();

    putJson('/api/leases/' . $ulid, ['monthly_payment_amount' => '1200000.00'])
        ->assertOk()
        ->assertJsonPath('data.monthly_payment_amount', '1200000.00');

    postJson('/api/leases/preview', [
        'term_months' => 12,
        'payment_timing' => 'arrears',
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'commencement_date' => '2027-01-01',
    ])->assertOk()->assertJsonStructure([
        'data' => ['initial_liability_amount', 'initial_rou_amount', 'schedule'],
    ]);

    postJson('/api/leases/' . $ulid . '/commence')
        ->assertOk()
        ->assertJsonPath('data.status', LeaseContract::STATUS_ACTIVE)
        ->assertJsonCount(36, 'data.schedules');

    $contract = LeaseContract::query()->where('ulid', $ulid)->firstOrFail();
    $firstSchedule = $contract->schedules()->orderBy('period_number')->firstOrFail();

    postJson('/api/leases/' . $ulid . '/schedules/' . $firstSchedule->ulid . '/post')
        ->assertOk()
        ->assertJsonPath('data.status', LeaseSchedule::STATUS_POSTED);

    postJson('/api/leases/' . $ulid . '/remeasure', [
        'new_monthly_payment_amount' => '1300000.00',
        'new_annual_ibr_percent' => '9.0000',
        'new_term_months' => 24,
        'remeasurement_date' => '2027-03-01',
        'exchange_rate' => '1.000000',
    ])->assertOk()->assertJsonPath('data.version', 2);

    putJson('/api/leases/' . $ulid, ['monthly_payment_amount' => '1400000.00'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'lease.not_draft');
    deleteJson('/api/leases/' . $ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'lease.not_draft');

    $secondPayload = $payload;
    $secondPayload['contract_number'] = 'SEWA-2027-0002';
    $secondUlid = (string) postJson('/api/leases', $secondPayload)->assertCreated()->json('data.ulid');
    deleteJson('/api/leases/' . $secondUlid)->assertNoContent();

    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
    getJson('/api/leases')->assertForbidden();

    Sanctum::actingAs(createTestUserWithPermissions(['lease']), ['*']);
    postJson('/api/leases/' . $ulid . '/commence')->assertForbidden();

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignContract = LeaseContract::query()->create(leasePostingContractPayload($fixture, [
        'company_id' => $foreignCompany->id,
        'branch_id' => $foreignBranch->id,
        'contract_number' => 'SEWA-2027-0003',
    ]));

    Sanctum::actingAs($user, ['*']);
    getJson('/api/leases/' . $foreignContract->ulid)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/leases/' . $foreignContract->ulid . '/commence')->assertForbidden();
})->group('lease-contracts');
