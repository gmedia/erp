<?php

use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('consolidation');

function mbicCurrency(string $code, string $name, string $symbol, bool $isBase = false): Currency
{
    return Currency::query()->firstOrCreate(
        ['code' => $code],
        [
            'name' => $name,
            'symbol' => $symbol,
            'decimal_places' => 2,
            'is_base' => $isBase,
            'is_active' => true,
        ],
    );
}

function mbicParent(Currency $idr): Company
{
    $parent = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $parent->update([
        'base_currency_id' => $idr->id,
        'parent_company_id' => null,
        'ownership_percentage' => '100.00',
        'consolidation_method' => Company::CONSOLIDATION_FULL,
        'is_active' => true,
    ]);

    return $parent->refresh();
}

function mbicChild(Company $parent, Currency $currency, string $ownership): Company
{
    return Company::factory()->create([
        'base_currency_id' => $currency->id,
        'parent_company_id' => $parent->id,
        'ownership_percentage' => $ownership,
        'consolidation_method' => Company::CONSOLIDATION_FULL,
        'acquisition_date' => '2025-01-01',
        'acquisition_exchange_rate' => null,
        'is_active' => true,
    ]);
}

function mbicFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => 'FY-2026-mbic',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * @return array<string, Account>
 */
function mbicAccounts(FiscalYear $fiscalYear): array
{
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $definitions = [
        '11110' => ['Cash in Banks', 'asset', 'debit'],
        '11300' => ['Inventory', 'asset', 'debit'],
        '11900' => ['Intercompany Receivable', 'asset', 'debit'],
        '12500' => ['Right-of-Use Asset', 'asset', 'debit'],
        '21900' => ['Intercompany Payable', 'liability', 'credit'],
        '22500' => ['Lease Liability', 'liability', 'credit'],
        '31000' => ['Paid-in Capital', 'equity', 'credit'],
        '32000' => ['Retained Earnings', 'equity', 'credit'],
        '33000' => ['Cumulative Translation Adjustment', 'equity', 'credit'],
        '34000' => ['Non-Controlling Interest', 'equity', 'credit'],
        '41000' => ['Sales Revenue', 'revenue', 'credit'],
        '41950' => ['Intercompany Revenue', 'revenue', 'credit'],
        '51000' => ['Operating Expense', 'expense', 'debit'],
        '51950' => ['Intercompany Expense', 'expense', 'debit'],
    ];

    $accounts = [];
    foreach ($definitions as $code => [$name, $type, $normalBalance]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'level' => 3,
            'is_active' => true,
        ]);
    }

    return $accounts;
}

/**
 * @param  array<string, Account>  $accounts
 * @param  array<int, array{0: string, 1: string, 2: string}>  $lines
 */
function mbicPost(
    Company $company,
    FiscalYear $fiscalYear,
    array $accounts,
    string $date,
    array $lines,
    string $bookCode = 'STATUTORY',
): JournalEntry {
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $date,
        'status' => 'posted',
        'journal_type' => 'general',
        'book_code' => $bookCode,
        'branch_id' => null,
    ]);

    foreach ($lines as [$code, $debit, $credit]) {
        $entry->lines()->create([
            'account_id' => $accounts[$code]->id,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    return $entry;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function mbicLot(
    Company $parent,
    Company $seller,
    Company $buyer,
    Product $product,
    array $overrides = [],
): IntercompanyInventoryLotLedger {
    static $sequence = 0;
    $sequence++;

    return IntercompanyInventoryLotLedger::query()->create([
        'parent_company_id' => $parent->id,
        'seller_company_id' => $seller->id,
        'buyer_company_id' => $buyer->id,
        'product_id' => $product->id,
        'lot_code' => sprintf('LOT-MBIC-%04d', $sequence),
        'transfer_reference' => sprintf('TR-MBIC-%04d', $sequence),
        'transfer_date' => '2026-03-15',
        'quantity_transferred' => '100.0000',
        'quantity_on_hand' => '100.0000',
        'seller_unit_cost_functional' => '100.0000',
        'buyer_unit_cost_functional' => '150.0000',
        ...$overrides,
    ]);
}

/**
 * @param  array<int, string>  $permissions
 */
function mbicUser(Company $company, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

function mbicIfrsBook(Company $company): AccountingBook
{
    return AccountingBook::query()->firstOrCreate(
        ['company_id' => $company->id, 'code' => AccountingBook::CODE_IFRS],
        [
            'name' => 'IFRS Ledger',
            'standard' => 'IFRS',
            'ledger_mode' => AccountingBook::MODE_EXTENSION,
            'base_book_code' => AccountingBook::CODE_STATUTORY,
            'is_active' => true,
        ],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mbicPayload(Company $parent, FiscalYear $fiscalYear, Currency $reporting, array $overrides = []): array
{
    return [
        'parent_company_id' => $parent->id,
        'fiscal_year_id' => $fiscalYear->id,
        'as_of_date' => '2026-06-30',
        'reporting_currency_id' => $reporting->id,
        ...$overrides,
    ];
}

describe('Konsolidasi multi-book dan eliminasi laba persediaan antar perusahaan', function () {
    it('menjalankan buku STATUTORY dan IFRS extension secara paralel untuk lingkup konsolidasi yang sama', function () {
        $idr = mbicCurrency('IDR', 'Rupiah Indonesia', 'Rp', true);
        $parent = mbicParent($idr);
        $sub = mbicChild($parent, $idr, '80.00');
        mbicIfrsBook($parent);
        mbicIfrsBook($sub);
        $fiscalYear = mbicFiscalYear();
        $accounts = mbicAccounts($fiscalYear);

        mbicPost($parent, $fiscalYear, $accounts, '2026-01-05', [
            ['11110', '10000000.00', '0.00'],
            ['31000', '0.00', '10000000.00'],
        ]);
        mbicPost($sub, $fiscalYear, $accounts, '2026-01-05', [
            ['11110', '5000000.00', '0.00'],
            ['31000', '0.00', '5000000.00'],
        ]);

        // IFRS extension delta on the parent only: ROU asset, lease liability, and depreciation expense.
        mbicPost($parent, $fiscalYear, $accounts, '2026-03-14', [
            ['12500', '2000000.00', '0.00'],
            ['22500', '0.00', '2000000.00'],
        ], 'IFRS');
        mbicPost($parent, $fiscalYear, $accounts, '2026-03-15', [
            ['51000', '500000.00', '0.00'],
            ['11110', '0.00', '500000.00'],
        ], 'IFRS');

        Sanctum::actingAs(mbicUser($parent, [
            'view_all_companies',
            'consolidation_report',
            'consolidation_report.run',
        ]));

        $statutory = postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr, [
            'book_code' => 'STATUTORY',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.book_code', 'STATUTORY')
            ->assertJsonPath('data.report.book_code', 'STATUTORY')
            ->assertJsonPath('data.report.balance_sheet.total_assets', '15000000.00')
            ->assertJsonPath('data.report.balance_sheet.total_liabilities', '0.00')
            ->assertJsonPath('data.report.balance_sheet.balance_diff', '0.00')
            ->assertJsonPath('data.report.balance_sheet.difference', '0.00')
            ->assertJsonPath('data.report.trial_balance.difference', '0.00');

        $ifrs = postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr, [
            'book_code' => 'IFRS',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.book_code', 'IFRS')
            ->assertJsonPath('data.report.book_code', 'IFRS')
            ->assertJsonPath('data.report.balance_sheet.total_assets', '16500000.00')
            ->assertJsonPath('data.report.balance_sheet.total_liabilities', '2000000.00')
            ->assertJsonPath('data.report.balance_sheet.balance_diff', '0.00')
            ->assertJsonPath('data.report.balance_sheet.difference', '0.00')
            ->assertJsonPath('data.report.trial_balance.difference', '0.00');

        $statutoryUlid = (string) $statutory->json('data.ulid');
        $ifrsUlid = (string) $ifrs->json('data.ulid');

        expect($statutoryUlid)->not->toBe($ifrsUlid)
            ->and(ConsolidationRun::query()->count())->toBe(2);

        getJson('/api/consolidation-runs?book_code=IFRS')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ifrsUlid);
        getJson('/api/consolidation-runs?book_code=statutory')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $statutoryUlid);
        getJson('/api/consolidation-runs')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr, ['book_code' => 'IFRS']))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'consolidation.run_already_exists');

        expect(ConsolidationRun::query()->count())->toBe(2);
    });

    it('menerapkan eliminasi persediaan tahun berjalan downstream, upstream, dan lateral multivaluta dengan aljabar NCI tepat', function () {
        $idr = mbicCurrency('IDR', 'Rupiah Indonesia', 'Rp', true);
        $usd = mbicCurrency('USD', 'Dolar Amerika Serikat', '$');
        $eur = mbicCurrency('EUR', 'Euro', '€');
        $parent = mbicParent($idr);
        $subA = mbicChild($parent, $usd, '75.00');
        $subB = mbicChild($parent, $eur, '80.00');
        $fiscalYear = mbicFiscalYear();
        $accounts = mbicAccounts($fiscalYear);
        $product = Product::factory()->create();

        mbicPost($parent, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '100000000.00', '0.00'],
            ['31000', '0.00', '100000000.00'],
        ]);
        mbicPost($parent, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '10000000.00', '0.00'],
            ['41000', '0.00', '10000000.00'],
        ]);
        mbicPost($subA, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '10000.00', '0.00'],
            ['31000', '0.00', '10000.00'],
        ]);
        mbicPost($subA, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '10000.00', '0.00'],
            ['41000', '0.00', '10000.00'],
        ]);
        mbicPost($subB, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '10000.00', '0.00'],
            ['31000', '0.00', '10000.00'],
        ]);
        mbicPost($subB, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '10000.00', '0.00'],
            ['41000', '0.00', '10000.00'],
        ]);

        // Downstream: parent (100%) -> subB (80%): profit 100 x (60 EUR x 17.500 - 1.000.000) = 5.000.000, NCI 0.
        $downstream = mbicLot($parent, $parent, $subB, $product, [
            'transfer_date' => '2026-02-15',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '1000000.0000',
            'buyer_unit_cost_functional' => '60.0000',
        ]);

        // Upstream: subB (80%) -> parent: profit 10 x (1.800.000 - 100 EUR x 17.500) = 500.000, NCI 20% = 100.000.
        $upstream = mbicLot($parent, $subB, $parent, $product, [
            'transfer_date' => '2026-04-10',
            'quantity_transferred' => '10.0000',
            'quantity_on_hand' => '10.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '1800000.0000',
        ]);

        // Lateral: subA (75%) -> subB (80%): profit 2 x (1.000 EUR x 17.500 - 100 USD x 16.000) = 31.800.000, NCI 25% = 7.950.000.
        $lateral = mbicLot($parent, $subA, $subB, $product, [
            'transfer_date' => '2026-05-20',
            'quantity_transferred' => '2.0000',
            'quantity_on_hand' => '2.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '1000.0000',
        ]);

        Sanctum::actingAs(mbicUser($parent, [
            'view_all_companies',
            'consolidation_report',
            'consolidation_report.run',
        ]));

        $response = postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr, [
            'book_code' => 'STATUTORY',
            'rate_overrides' => [
                $subA->id => ['closing_rate' => '16000', 'average_rate' => '16000', 'historical_rate' => '16000'],
                $subB->id => ['closing_rate' => '17500', 'average_rate' => '17500', 'historical_rate' => '17500'],
            ],
        ]))->assertCreated();

        $report = $response->json('data.report');

        expect($report['book_code'])->toBe('STATUTORY')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00')
            ->and($report['balance_sheet']['difference'])->toBe('0.00')
            ->and($report['trial_balance']['difference'])->toBe('0.00')
            ->and($report['balance_sheet']['total_assets'])->toBe('742700000.00')
            ->and($report['income_statement']['total_expenses'])->toBe('37300000.00')
            ->and($report['income_statement']['consolidated_net_income'])->toBe('307700000.00')
            ->and($report['income_statement']['net_income_attributable_to_nci'])->toBe('66950000.00')
            ->and($report['income_statement']['net_income_attributable_to_owners'])->toBe('240750000.00')
            ->and($report['balance_sheet']['non_controlling_interest']['balance'])->toBe('141950000.00')
            ->and($report['balance_sheet']['controlling_equity'])->toBe('600750000.00')
            ->and($report['summary']['total_eliminations'])->toBe('37300000.00');

        $eliminations = collect($report['eliminations'])
            ->where('elimination_type', 'auto_ic_unrealized_inventory')
            ->values();

        expect($eliminations)->toHaveCount(3)
            ->and($eliminations->pluck('amount')->all())->toBe(['5000000.00', '500000.00', '31800000.00'])
            ->and($eliminations->pluck('debit_account_code')->unique()->all())->toBe(['51950'])
            ->and($eliminations->pluck('credit_account_code')->unique()->all())->toBe(['11300']);

        $run = ConsolidationRun::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($run->eliminations()->where('elimination_type', 'auto_ic_unrealized_inventory')->count())->toBe(3);

        foreach ([$downstream, $upstream, $lateral] as $lot) {
            expect($lot->refresh()->locked_consolidation_run_id)->toBe($run->id);
        }
    });

    it('mengeliminasi lot carryover tahun sebelumnya tanpa memotong NCI dua kali dan tetap seimbang', function () {
        $idr = mbicCurrency('IDR', 'Rupiah Indonesia', 'Rp', true);
        $parent = mbicParent($idr);
        $sub = mbicChild($parent, $idr, '80.00');
        $fiscalYear = mbicFiscalYear();
        $accounts = mbicAccounts($fiscalYear);
        $product = Product::factory()->create();

        mbicPost($parent, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '10000000.00', '0.00'],
            ['31000', '0.00', '10000000.00'],
        ]);
        mbicPost($parent, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '1000000.00', '0.00'],
            ['41000', '0.00', '1000000.00'],
        ]);
        mbicPost($sub, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '5000000.00', '0.00'],
            ['31000', '0.00', '5000000.00'],
        ]);
        mbicPost($sub, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '500000.00', '0.00'],
            ['41000', '0.00', '500000.00'],
        ]);

        $lot = mbicLot($parent, $sub, $parent, $product, [
            'transfer_date' => '2025-12-15',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        Sanctum::actingAs(mbicUser($parent, [
            'view_all_companies',
            'consolidation_report',
            'consolidation_report.run',
        ]));

        $response = postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr))->assertCreated();
        $report = $response->json('data.report');

        expect($report['balance_sheet']['balance_diff'])->toBe('0.00')
            ->and($report['balance_sheet']['difference'])->toBe('0.00')
            ->and($report['trial_balance']['difference'])->toBe('0.00')
            ->and($report['balance_sheet']['total_assets'])->toBe('16495000.00')
            ->and($report['income_statement']['net_income_attributable_to_nci'])->toBe('100000.00')
            ->and($report['income_statement']['net_income_attributable_to_owners'])->toBe('1400000.00')
            ->and($report['balance_sheet']['non_controlling_interest']['balance'])->toBe('1099000.00')
            ->and($report['summary']['nci_net_income'])->toBe('100000.00')
            ->and($report['summary']['nci_equity'])->toBe('1099000.00');

        $eliminations = collect($report['eliminations'])
            ->where('elimination_type', 'auto_ic_unrealized_inventory')
            ->values();

        expect($eliminations)->toHaveCount(2)
            ->and($eliminations[0])->toMatchArray([
                'debit_account_code' => '32000',
                'credit_account_code' => '11300',
                'amount' => '4000.00',
                'source_company_id' => $sub->id,
                'target_company_id' => $parent->id,
            ])
            ->and($eliminations[1])->toMatchArray([
                'debit_account_code' => '34000',
                'credit_account_code' => '11300',
                'amount' => '1000.00',
                'source_company_id' => $sub->id,
                'target_company_id' => $parent->id,
            ]);

        $run = ConsolidationRun::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($lot->refresh()->locked_consolidation_run_id)->toBe($run->id)
            ->and($run->eliminations()->where('elimination_type', 'auto_ic_unrealized_inventory')->count())->toBe(2);
    });

    it('membuat recompute idempoten untuk book_code dan eliminasi otomatis IC, menjaga eliminasi manual, serta mengunci lot', function () {
        $idr = mbicCurrency('IDR', 'Rupiah Indonesia', 'Rp', true);
        $parent = mbicParent($idr);
        $sub = mbicChild($parent, $idr, '80.00');
        mbicIfrsBook($parent);
        mbicIfrsBook($sub);
        $fiscalYear = mbicFiscalYear();
        $accounts = mbicAccounts($fiscalYear);
        $product = Product::factory()->create();

        mbicPost($parent, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '10000000.00', '0.00'],
            ['31000', '0.00', '10000000.00'],
        ]);
        mbicPost($parent, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '1000000.00', '0.00'],
            ['41000', '0.00', '1000000.00'],
        ]);
        mbicPost($sub, $fiscalYear, $accounts, '2026-01-05', [
            ['11300', '5000000.00', '0.00'],
            ['31000', '0.00', '5000000.00'],
        ]);
        mbicPost($sub, $fiscalYear, $accounts, '2026-03-01', [
            ['11110', '500000.00', '0.00'],
            ['41000', '0.00', '500000.00'],
        ]);
        mbicPost($parent, $fiscalYear, $accounts, '2026-04-01', [
            ['11110', '1000000.00', '0.00'],
            ['41000', '0.00', '1000000.00'],
        ], 'IFRS');

        $lot = mbicLot($parent, $sub, $parent, $product, [
            'transfer_date' => '2026-04-10',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        Sanctum::actingAs(mbicUser($parent, [
            'view_all_companies',
            'consolidation_report',
            'consolidation_report.run',
            'ic_inventory_elimination',
            'ic_inventory_elimination.edit',
            'ic_inventory_elimination.delete',
        ]));

        $created = postJson('/api/consolidation-runs', mbicPayload($parent, $fiscalYear, $idr, [
            'book_code' => ' ifrs ',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.book_code', 'IFRS')
            ->assertJsonPath('data.report.book_code', 'IFRS')
            ->assertJsonPath('data.report.balance_sheet.balance_diff', '0.00')
            ->assertJsonPath('data.report.trial_balance.difference', '0.00');

        $ulid = (string) $created->json('data.ulid');
        $run = ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail();

        expect($run->book_code)->toBe('IFRS')
            ->and($lot->refresh()->locked_consolidation_run_id)->toBe($run->id);

        $automatic = $run->eliminations()->where('is_automatic', true)->get();

        expect($automatic)->toHaveCount(1)
            ->and($automatic->first()->elimination_type)->toBe('auto_ic_unrealized_inventory')
            ->and($automatic->first()->debit_account_code)->toBe('51950')
            ->and($automatic->first()->credit_account_code)->toBe('11300')
            ->and($automatic->first()->amount)->toBe('5000.00');

        $manualResponse = postJson("/api/consolidation-runs/{$ulid}/eliminations", [
            'elimination_type' => 'manual_other',
            'debit_account_code' => '41000',
            'credit_account_code' => '11300',
            'amount' => '1000.00',
            'description' => 'Manual adjustment preserved across recomputes',
        ])->assertCreated();

        $manualRow = collect($manualResponse->json('data.eliminations'))->firstWhere('is_automatic', false);
        expect($manualRow)->not->toBeNull();
        $manualUlid = (string) ($manualRow['ulid'] ?? '');
        expect($manualUlid)->not->toBe('');

        $first = postJson("/api/consolidation-runs/{$ulid}/recompute")->assertOk();
        $second = postJson("/api/consolidation-runs/{$ulid}/recompute")->assertOk();

        expect($first->json('data.book_code'))->toBe('IFRS')
            ->and($second->json('data.book_code'))->toBe('IFRS')
            ->and($second->json('data.report'))->toBe($first->json('data.report'))
            ->and($second->json('data.summary'))->toBe($first->json('data.summary'));

        $run->refresh();

        expect($run->book_code)->toBe('IFRS')
            ->and($run->eliminations()->where('is_automatic', true)->count())->toBe(1)
            ->and($run->eliminations()->where('elimination_type', 'auto_ic_unrealized_inventory')->count())->toBe(1)
            ->and($run->eliminations()->where('is_automatic', false)->count())->toBe(1)
            ->and($run->eliminations()->where('is_automatic', false)->first()->ulid)->toBe($manualUlid)
            ->and($lot->refresh()->locked_consolidation_run_id)->toBe($run->id);

        getJson("/api/ic-inventory-eliminations/{$lot->ulid}")
            ->assertOk()
            ->assertJsonPath('data.locked_consolidation_run_id', $run->id);

        putJson("/api/ic-inventory-eliminations/{$lot->ulid}", ['notes' => 'Terkunci run konsolidasi'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.locked_by_consolidation');

        deleteJson("/api/ic-inventory-eliminations/{$lot->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.locked_by_consolidation');
    });
});
