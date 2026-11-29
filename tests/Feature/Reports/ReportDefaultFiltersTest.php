<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('report-default-filters');

beforeEach(function () {
    $this->user = createTestUserWithPermissions([]);
});

test('it returns the preferred report filters from seeded data', function () {
    $fiscalYear = FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $budget = Budget::factory()->approved()->create(['fiscal_year_id' => $fiscalYear->id]);

    $account = Account::factory()->create([
        'code' => '11110',
        'type' => 'asset',
        'is_active' => true,
        'is_cash_flow' => true,
    ]);

    $journalEntry = JournalEntry::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => '2026-02-01',
        'status' => 'posted',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journalEntry->id,
        'account_id' => $account->id,
        'debit' => 150000,
        'credit' => 0,
    ]);

    $customer = Customer::factory()->create();
    CustomerInvoice::factory()->sent()->create(['customer_id' => $customer->id]);

    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('fiscal_year_id', $fiscalYear->id)
        ->assertJsonPath('budget_id', $budget->id)
        ->assertJsonPath('account_id', $account->id)
        ->assertJsonPath('customer_id', $customer->id)
        ->assertJsonPath('start_date', '2026-01-01')
        ->assertJsonPath('end_date', '2026-12-31')
        ->assertJsonPath('labels.fiscal_year_id', $fiscalYear->name)
        ->assertJsonPath('labels.budget_id', $budget->name)
        ->assertJsonPath('labels.account_id', $account->name)
        ->assertJsonPath('labels.customer_id', $customer->name);
});

test('it returns null defaults when no report data exists', function () {
    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJson([
            'fiscal_year_id' => null,
            'budget_id' => null,
            'account_id' => null,
            'customer_id' => null,
            'start_date' => null,
            'end_date' => null,
        ])
        ->assertJsonPath('labels.fiscal_year_id', null)
        ->assertJsonPath('labels.budget_id', null)
        ->assertJsonPath('labels.account_id', null)
        ->assertJsonPath('labels.customer_id', null);
});
