<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Setting;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\FinancialReportService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function cdpConfirmed(Branch $branch, array $overrides = []): CustomerDownPayment
{
    $ulid = postJson('/api/customer-down-payments', cdpPayload($branch, $overrides))->assertCreated()->json('data.ulid');
    postJson("/api/customer-down-payments/{$ulid}/confirm")->assertOk();

    return cdpFind($ulid);
}

function cdpUsdRate(string $rate, string $from, string $type = ExchangeRate::TYPE_COMMERCIAL_PSAK10): void
{
    ExchangeRate::query()->create([
        'company_id' => null,
        'branch_id' => null,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate' => $rate,
        'rate_type' => $type,
        'effective_from' => $from,
        'is_active' => true,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $nodes
 * @return array<string, mixed>|null
 */
function cdpReportNode(array $nodes, string $code): ?array
{
    foreach ($nodes as $node) {
        $found = $node['code'] === $code ? $node : cdpReportNode($node['children'] ?? [], $code);

        if ($found !== null) {
            return $found;
        }
    }

    return null;
}

test('without VAT the receipt is Dr bank / Cr 21320 on the down payment date', function () {
    $downPayment = cdpConfirmed($this->branch);
    $journal = $downPayment->journalEntry;

    expect(cdpJournalLines($journal))->toBe([
        '11110' => ['10000000.00', '0.00'],
        '21320' => ['0.00', '10000000.00'],
    ])
        ->and($journal->status)->toBe('posted')
        ->and($journal->journal_type)->toBe('system')
        ->and($journal->entry_date->toDateString())->toBe('2026-06-10')
        ->and($journal->reference)->toBe($downPayment->dp_number)
        ->and($journal->source_type)->toBe(CustomerDownPayment::class)
        ->and((int) $journal->source_id)->toBe($downPayment->id)
        ->and($journal->branch_id)->toBe($this->branch->id)
        ->and($journal->company_id)->toBe($this->branch->company_id);
});

test('with VAT the net amount stays the base, also for a rule marked inclusive', function (bool $isInclusive) {
    $group = cdpTaxGroup(['is_inclusive' => $isInclusive]);
    // PPN masukan dan pemotongan pada grup yang sama tidak ikut dihitung.
    TaxRule::factory()->create(['tax_group_id' => $group->id, 'tax_type' => 'ppn_input', 'rate_percent' => 11, 'effective_from' => '2026-01-01']);
    TaxRule::factory()->withholding()->create(['tax_group_id' => $group->id, 'rate_percent' => 2, 'effective_from' => '2026-01-01']);

    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => $group->id]);

    expect($downPayment->only(['amount', 'dpp_amount', 'tax_amount', 'tax_amount_idr', 'total_amount', 'base_amount', 'rate_percent_snapshot', 'dpp_multiplier_snapshot', 'tax_exchange_rate']))->toBe([
        'amount' => '10000000.00',
        'dpp_amount' => '9166666.70',
        'tax_amount' => '1100000.00',
        'tax_amount_idr' => '1100000.00',
        'total_amount' => '11100000.00',
        'base_amount' => '11100000.00',
        'rate_percent_snapshot' => '12.0000',
        'dpp_multiplier_snapshot' => '0.91666667',
        'tax_exchange_rate' => '1.000000',
    ])
        ->and($downPayment->taxRule->tax_type)->toBe('ppn_output')
        ->and($downPayment->taxRule->is_inclusive)->toBe($isInclusive)
        ->and(cdpJournalLines($downPayment->journalEntry))->toBe([
            '11110' => ['11100000.00', '0.00'],
            '21320' => ['0.00', '10000000.00'],
            '21300' => ['0.00', '1100000.00'],
        ]);
})->with(['exclusive rule' => [false], 'inclusive rule' => [true]]);

test('a 0% output VAT rule posts no VAT line', function () {
    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup(['rate_percent' => 0])->id]);

    expect($downPayment->tax_rule_id)->not->toBeNull()
        ->and(cdpJournalLines($downPayment->journalEntry))->toBe([
            '11110' => ['10000000.00', '0.00'],
            '21320' => ['0.00', '10000000.00'],
        ]);
});

test('a tax group without an active output VAT rule on the date is refused', function (Closure $group) {
    postJson('/api/customer-down-payments', cdpPayload($this->branch, ['tax_group_id' => $group()->id]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.tax_rule_not_effective');

    expect(CustomerDownPayment::query()->exists())->toBeFalse();
})->with([
    'no rules' => [fn () => TaxGroup::factory()->create()],
    'input VAT only' => [fn () => cdpTaxGroup(['tax_type' => 'ppn_input'])],
    'withholding only' => [fn () => cdpTaxGroup(['is_withholding' => true])],
    'not effective yet' => [fn () => cdpTaxGroup(['effective_from' => '2026-06-11'])],
    'expired' => [fn () => cdpTaxGroup(['effective_to' => '2026-06-09'])],
    'inactive rule' => [fn () => cdpTaxGroup(['is_active' => false])],
    'inactive group' => [fn () => tap(cdpTaxGroup())->update(['is_active' => false])],
]);

test('foreign currency converts at the commercial rate and the bank line absorbs the rounding', function () {
    cdpUsdRate('15600', '2026-06-01', ExchangeRate::TYPE_TAX_KMK);
    $group = cdpTaxGroup(['rate_percent' => 11, 'dpp_multiplier' => 1]);

    $downPayment = cdpConfirmed($this->branch, [
        'currency' => 'USD',
        'exchange_rate' => '15500.333333',
        'amount' => '100.01',
        'tax_group_id' => $group->id,
    ]);

    // Total x kurs = 1.720.692,00. Baris per baris menghasilkan satu sen lebih, dan bank harus mengikutinya.
    expect(bcmul('111.01', '15500.333333', 8))->toStartWith('1720692.00')
        ->and($downPayment->total_amount)->toBe('111.01')
        ->and($downPayment->base_amount)->toBe('1720692.01')
        ->and(cdpJournalLines($downPayment->journalEntry))->toBe([
            '11110' => ['1720692.01', '0.00'],
            '21320' => ['0.00', '1550188.34'],
            '21300' => ['0.00', '170503.67'],
        ])
        // Kurs KMK hanya untuk nilai PPN dalam rupiah.
        ->and($downPayment->tax_exchange_rate)->toBe('15600.000000')
        ->and($downPayment->tax_amount_idr)->toBe('171600.00');
});

test('foreign currency without a rate uses the commercial rate of the date, also for VAT when there is no KMK rate', function () {
    cdpUsdRate('15500', '2026-06-01');
    cdpUsdRate('16000', '2026-06-12');

    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'amount' => '1000.00', 'tax_group_id' => cdpTaxGroup()->id]);

    expect($downPayment->exchange_rate)->toBe('15500.000000')
        ->and($downPayment->tax_exchange_rate)->toBe('15500.000000')
        ->and($downPayment->base_amount)->toBe('17205000.00');
});

test('a back-dated down payment posts to the COA of its date', function () {
    // CoaSeeder hanya memberi 21320 ke COA 2026; migrasi memberikannya ke setiap versi.
    (require glob(database_path('migrations/*_ensure_customer_down_payment_account.php'))[0])->up();
    $liability2025 = cdpAccount('21320', 'COA 2025 Standard');

    expect((int) Setting::get('customer_down_payment_account_id'))->toBe(cdpAccount('21320')->id);

    $downPayment = cdpConfirmed($this->branch, [
        'dp_date' => '2025-12-20',
        'bank_account_id' => cdpAccount('11100', 'COA 2025 Standard')->id,
    ]);

    expect($downPayment->dp_number)->toBe('DP-2025-000001')
        ->and($downPayment->journalEntry->fiscalYear->name)->toBe('2025')
        ->and($downPayment->journalEntry->lines()->pluck('account_id')->all())->toContain($liability2025->id)
        ->and($downPayment->journalEntry->lines()->with('account')->get()->pluck('account.coa_version_id')->unique()->all())->toBe([$liability2025->coa_version_id]);
});

test('confirming into a closed period or year is refused and leaves the draft untouched', function (Closure $close) {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->assertCreated()->json('data.ulid');
    $close(FiscalYear::query()->where('name', '2026')->sole(), $this->branch);

    postJson("/api/customer-down-payments/{$ulid}/confirm")->assertUnprocessable()->assertJsonValidationErrors('entry_date');

    expect(cdpFind($ulid)->status)->toBe('draft')
        ->and(cdpFind($ulid)->confirmed_at)->toBeNull()
        ->and(JournalEntry::query()->where('source_type', CustomerDownPayment::class)->exists())->toBeFalse();
})->with([
    'closed month' => [fn (FiscalYear $year, Branch $branch) => PeriodClosing::factory()->closed()->create([
        'company_id' => $branch->company_id,
        'fiscal_year_id' => $year->id,
        'period_month' => 6,
        'period_year' => 2026,
    ])],
    'closed year' => [fn (FiscalYear $year) => $year->update(['status' => 'closed'])],
]);

test('the balance sheet shows the balance under current liabilities and cash flow shows an operating inflow', function () {
    cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup()->id]);
    $fiscalYearId = FiscalYear::query()->where('name', '2026')->value('id');
    $reports = app(FinancialReportService::class);
    $scope = ['branchId' => $this->branch->id, 'companyId' => $this->branch->company_id];

    $currentLiabilities = cdpReportNode($reports->getBalanceSheet($fiscalYearId, null, ...$scope)['liabilities'], '21000');
    $balance = cdpReportNode($currentLiabilities['children'], '21320');

    expect((float) $balance['balance'])->toBe(10000000.0)
        ->and($reports->getCashFlowActivityTotals($fiscalYearId, ...$scope))->toBe(['operating' => 11100000.0, 'investing' => 0.0, 'financing' => 0.0])
        ->and($reports->getCashNetChange($fiscalYearId, ...$scope))->toBe(11100000.0);
});

test('FX revaluation leaves the down payment at its historical rate', function () {
    cdpUsdRate('15500', '2026-06-01');
    cdpUsdRate('16000', '2026-06-30');
    cdpConfirmed($this->branch, ['currency' => 'USD', 'amount' => '1000.00']);
    // Pembanding moneter: faktur ini harus direvaluasi, uang mukanya tidak.
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $this->branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $this->branch->id])->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_date' => '2026-06-10',
        'currency' => 'USD',
        'exchange_rate' => '15500',
        'grand_total' => '200.00',
        'amount_due' => '200.00',
    ]);
    Sanctum::actingAs(cdpUser($this->branch, ['fx_revaluation', 'fx_revaluation.create', 'fx_revaluation.post']));

    $revaluation = postJson('/api/fx-revaluations', ['revaluation_date' => '2026-06-30', 'branch_id' => $this->branch->id])->assertCreated();
    postJson("/api/fx-revaluations/{$revaluation->json('data.ulid')}/post")->assertOk();

    $liability = Account::query()->whereKey(Setting::get('customer_down_payment_account_id'))->sole();

    expect(array_column($revaluation->json('data.lines'), 'source_id'))->toBe([$invoice->id])
        ->and($revaluation->json('data.net_unrealized_fx'))->toEqual('100000.00')
        ->and($liability->journalLines()->count())->toBe(1)
        ->and((string) $liability->journalLines()->sole()->credit)->toBe('15500000.00');
});
