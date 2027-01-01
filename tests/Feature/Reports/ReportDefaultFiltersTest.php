<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Company;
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

test('it uses the open-invoice fiscal year for the default period on rollover', function () {
    $fy2026 = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $fy2027 = FiscalYear::factory()->create([
        'name' => '2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);

    JournalEntry::factory()->create([
        'fiscal_year_id' => $fy2027->id,
        'entry_date' => '2027-01-05',
        'status' => 'posted',
    ]);

    $customer = Customer::factory()->create();
    CustomerInvoice::factory()->sent()->create([
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fy2026->id,
        'invoice_date' => '2026-12-20',
        'due_date' => '2027-01-19',
        'grand_total' => 100,
        'amount_due' => 100,
    ]);

    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('fiscal_year_id', $fy2027->id)
        ->assertJsonPath('start_date', '2026-01-01')
        ->assertJsonPath('end_date', '2026-12-31');
});

test('it scopes the default period to the preferred customer on rollover', function () {
    $fy2026 = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $fy2027 = FiscalYear::factory()->create([
        'name' => '2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);

    JournalEntry::factory()->create([
        'fiscal_year_id' => $fy2027->id,
        'entry_date' => '2027-01-05',
        'status' => 'posted',
    ]);

    $preferredCustomer = Customer::factory()->create();
    foreach (['2026-11-20', '2026-12-20'] as $index => $invoiceDate) {
        CustomerInvoice::factory()->sent()->create([
            'customer_id' => $preferredCustomer->id,
            'fiscal_year_id' => $fy2026->id,
            'invoice_number' => 'INV-ROLLOVER-A-' . $index,
            'invoice_date' => $invoiceDate,
            'due_date' => '2027-01-19',
            'grand_total' => 100,
            'amount_due' => 100,
        ]);
    }

    $otherCustomer = Customer::factory()->create();
    CustomerInvoice::factory()->sent()->create([
        'customer_id' => $otherCustomer->id,
        'fiscal_year_id' => $fy2027->id,
        'invoice_number' => 'INV-ROLLOVER-B-0',
        'invoice_date' => '2027-01-05',
        'due_date' => '2027-02-04',
        'grand_total' => 100,
        'amount_due' => 100,
    ]);

    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('fiscal_year_id', $fy2027->id)
        ->assertJsonPath('customer_id', $preferredCustomer->id)
        ->assertJsonPath('start_date', '2026-01-01')
        ->assertJsonPath('end_date', '2026-12-31');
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

test('the default budget belongs to the active company', function () {
    $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyB = Company::factory()->create();
    $budget = fn (Company $company, string $name, string $status, string $createdAt): Budget => Budget::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'name' => $name,
        'status' => $status,
        'approved_at' => $status === 'approved' ? $createdAt : null,
        'created_at' => $createdAt,
    ]);
    $draftA = $budget($companyA, 'Anggaran Operasional Pusat', 'draft', '2026-01-05');
    $approvedB = $budget($companyB, 'Anggaran Operasional Anak Usaha', 'approved', '2026-02-05');

    // Perusahaan A hanya punya draf: anggaran B yang sudah disetujui dan lebih baru tidak boleh menggantikannya.
    Sanctum::actingAs(createCompanyUser($companyA), ['*']);
    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('budget_id', $draftA->id)
        ->assertJsonPath('labels.budget_id', $draftA->name);

    Sanctum::actingAs(createCompanyUser($companyB), ['*']);
    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('budget_id', $approvedB->id)
        ->assertJsonPath('labels.budget_id', $approvedB->name);

    Sanctum::actingAs(createCompanyUser($companyA, ['view_all_companies']), ['*']);
    getJson('/api/reports/default-filters', ['X-Company-Id' => (string) $companyB->id])
        ->assertOk()
        ->assertJsonPath('budget_id', $approvedB->id);

    Sanctum::actingAs(createCompanyUser(Company::factory()->create()), ['*']);
    getJson('/api/reports/default-filters')
        ->assertOk()
        ->assertJsonPath('budget_id', null)
        ->assertJsonPath('labels.budget_id', null);
});
