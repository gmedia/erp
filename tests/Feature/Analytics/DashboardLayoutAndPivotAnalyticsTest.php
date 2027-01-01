<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\UserDashboardLayout;
use App\Services\Dashboard\DashboardWidgetCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('pivot-analytics');

/**
 * Aktor dengan izin tertentu dan penempatan aktif di perusahaan + cabang.
 *
 * @param  list<string>  $permissions
 * @return array{user: User, company: Company, branch: Branch|null}
 */
function pivotAnalyticsActor(
    array $permissions = [],
    ?Company $company = null,
    ?Branch $branch = null,
    bool $branchless = false,
): array {
    $company ??= Company::factory()->create();
    $branch ??= $branchless ? null : Branch::factory()->create(['company_id' => $company->id]);

    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branchless ? null : $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return ['user' => $user, 'company' => $company, 'branch' => $branch];
}

function pivotAnalyticsCustomer(Company $company, Branch $branch, string $name): Customer
{
    return Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => $name,
    ]);
}

function pivotAnalyticsSupplier(Company $company, Branch $branch, string $name): Supplier
{
    return Supplier::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => $name,
    ]);
}

function pivotAnalyticsInvoice(
    Company $company,
    Branch $branch,
    Customer $customer,
    FiscalYear $fiscalYear,
    string $date,
    string $amount,
    string $status = 'sent',
): CustomerInvoice {
    return CustomerInvoice::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => $date,
        'due_date' => $date,
        'status' => $status,
        'currency' => 'IDR',
        'subtotal' => $amount,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $amount,
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'amount_due' => $amount,
        'created_by' => null,
        'sent_by' => null,
        'sent_at' => null,
    ]);
}

function pivotAnalyticsBill(
    Company $company,
    Branch $branch,
    Supplier $supplier,
    FiscalYear $fiscalYear,
    string $date,
    string $amount,
    string $status = 'confirmed',
): SupplierBill {
    return SupplierBill::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fiscalYear->id,
        'bill_date' => $date,
        'due_date' => $date,
        'status' => $status,
        'currency' => 'IDR',
        'subtotal' => $amount,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $amount,
        'amount_paid' => '0.00',
        'amount_due' => $amount,
        'created_by' => null,
        'confirmed_by' => null,
        'confirmed_at' => null,
    ]);
}

function pivotAnalyticsAccount(string $type, string $name): Account
{
    return Account::factory()->create(['type' => $type, 'name' => $name]);
}

function pivotAnalyticsJournalLine(
    Company $company,
    Branch $branch,
    FiscalYear $fiscalYear,
    Account $account,
    string $date,
    string $debit,
    string $status = 'posted',
): JournalEntry {
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $date,
        'status' => $status,
        'journal_type' => 'general',
        'created_by' => null,
        'posted_by' => null,
        'posted_at' => $status === 'posted' ? now() : null,
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $account->id,
        'branch_id' => $branch->id,
        'debit' => $debit,
        'credit' => '0.00',
    ]);

    return $entry;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pivotAnalyticsUrl(array $overrides = []): string
{
    return '/api/analytics/pivot?' . http_build_query(array_merge([
        'dataset' => 'sales_invoices',
        'row_dim' => 'month',
        'col_dim' => 'status',
        'metric' => 'sum',
        'date_from' => '2027-01-01',
        'date_to' => '2027-02-28',
    ], $overrides));
}

// --- Layout widget dasbor ---------------------------------------------------------------------

test('layout default mengembalikan katalog lengkap tanpa override tersimpan', function () {
    $actor = pivotAnalyticsActor();
    Sanctum::actingAs($actor['user'], ['*']);

    $response = getJson('/api/dashboard/layout')->assertOk();
    $data = $response->json('data');

    expect($data['customized'])->toBeFalse()
        ->and(array_column($data['widgets'], 'widget_key'))->toBe(DashboardWidgetCatalog::keys())
        ->and(array_column($data['widgets'], 'position'))->toBe(range(0, count(DashboardWidgetCatalog::keys()) - 1))
        ->and($data['widgets'][0])->toMatchArray([
            'widget_key' => 'revenue_summary',
            'visible' => true,
            'size' => 'md',
        ])
        ->and($data['catalog'])->toHaveCount(count(DashboardWidgetCatalog::keys()));
});

test('layout PUT menyimpan urutan ukuran visibilitas dan menggabungkan widget katalog baru', function () {
    $actor = pivotAnalyticsActor();
    Sanctum::actingAs($actor['user'], ['*']);

    $payload = [
        'widgets' => [
            ['widget_key' => 'pivot_snapshot', 'visible' => true, 'size' => 'lg', 'position' => 0],
            ['widget_key' => 'revenue_summary', 'visible' => false, 'size' => 'sm', 'position' => 1],
            ['widget_key' => 'pending_approvals', 'visible' => true, 'size' => 'md', 'position' => 2],
        ],
    ];

    putJson('/api/dashboard/layout', $payload)
        ->assertOk()
        ->assertJsonPath('data.customized', true)
        ->assertJsonPath('data.widgets.0.widget_key', 'pivot_snapshot')
        ->assertJsonPath('data.widgets.1.widget_key', 'revenue_summary')
        ->assertJsonPath('data.widgets.1.visible', false)
        ->assertJsonPath('data.widgets.1.size', 'sm');

    $stored = UserDashboardLayout::query()
        ->where('user_id', $actor['user']->id)
        ->where('company_id', $actor['company']->id)
        ->first();

    expect($stored)->not->toBeNull();

    $get = getJson('/api/dashboard/layout')->assertOk()->json('data');
    $keys = array_column($get['widgets'], 'widget_key');

    expect($keys)->toHaveCount(count(DashboardWidgetCatalog::keys()))
        ->and(array_slice($keys, 0, 3))->toBe(['pivot_snapshot', 'revenue_summary', 'pending_approvals'])
        ->and(array_values(array_unique($keys)))->toHaveCount(count(DashboardWidgetCatalog::keys()))
        ->and(array_column($get['widgets'], 'position'))->toBe(range(0, count(DashboardWidgetCatalog::keys()) - 1));

    $appended = collect($get['widgets'])->firstWhere('widget_key', 'expense_summary');
    expect($appended)->toMatchArray(['visible' => true, 'size' => 'md']);

    // JSON tersimpan lama berisi widget tak dikenal tetap dinormalisasi aman saat dibaca.
    $stored?->update([
        'layout_json' => [
            'widgets' => [
                ['widget_key' => 'unknown_widget', 'visible' => true, 'size' => 'lg', 'position' => 0],
                ['widget_key' => 'cash_balance', 'visible' => false, 'size' => 'sm', 'position' => 5],
            ],
        ],
    ]);

    $normalized = getJson('/api/dashboard/layout')->assertOk()->json('data');
    expect(array_column($normalized['widgets'], 'widget_key'))->not->toContain('unknown_widget')
        ->and(array_column($normalized['widgets'], 'widget_key'))->toHaveCount(count(DashboardWidgetCatalog::keys()));
});

test('layout PUT menolak widget tak dikenal duplikat dan ukuran tidak valid dengan 422', function () {
    $actor = pivotAnalyticsActor();
    Sanctum::actingAs($actor['user'], ['*']);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'unknown_widget', 'visible' => true, 'size' => 'md', 'position' => 0],
        ],
    ])->assertStatus(422);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'revenue_summary', 'visible' => true, 'size' => 'md', 'position' => 0],
            ['widget_key' => 'revenue_summary', 'visible' => false, 'size' => 'sm', 'position' => 1],
        ],
    ])->assertStatus(422);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'revenue_summary', 'visible' => true, 'size' => 'xl', 'position' => 0],
        ],
    ])->assertStatus(422);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'revenue_summary', 'visible' => true, 'size' => 'md', 'position' => -1],
        ],
    ])->assertStatus(422);
});

test('layout DELETE menghapus override dan mengembalikan default', function () {
    $actor = pivotAnalyticsActor();
    Sanctum::actingAs($actor['user'], ['*']);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'pivot_snapshot', 'visible' => false, 'size' => 'lg', 'position' => 0],
        ],
    ])->assertOk();

    expect(UserDashboardLayout::query()->count())->toBe(1);

    $response = deleteJson('/api/dashboard/layout')->assertOk();
    $data = $response->json('data');

    expect($data['customized'])->toBeFalse()
        ->and(array_column($data['widgets'], 'widget_key'))->toBe(DashboardWidgetCatalog::keys())
        ->and(UserDashboardLayout::query()->count())->toBe(0);
});

test('layout terisolasi antar pengguna dan antar perusahaan', function () {
    $companyA = Company::factory()->create();
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $companyB = Company::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

    $actorA = pivotAnalyticsActor(['view_all_companies'], $companyA, $branchA);
    $actorB = pivotAnalyticsActor([], $companyA, $branchA);

    Sanctum::actingAs($actorA['user'], ['*']);

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'pivot_snapshot', 'visible' => true, 'size' => 'lg', 'position' => 0],
        ],
    ])->assertOk();

    $headerB = ['X-Company-Id' => (string) $companyB->id];

    // Perusahaan lain milik user yang sama belum punya override.
    getJson('/api/dashboard/layout', $headerB)
        ->assertOk()
        ->assertJsonPath('data.customized', false)
        ->assertJsonPath('data.widgets.0.widget_key', 'revenue_summary');

    putJson('/api/dashboard/layout', [
        'widgets' => [
            ['widget_key' => 'cash_balance', 'visible' => false, 'size' => 'sm', 'position' => 0],
        ],
    ], $headerB)->assertOk();

    expect(UserDashboardLayout::query()->where('user_id', $actorA['user']->id)->count())->toBe(2);

    getJson('/api/dashboard/layout')
        ->assertOk()
        ->assertJsonPath('data.customized', true)
        ->assertJsonPath('data.widgets.0.widget_key', 'pivot_snapshot');

    getJson('/api/dashboard/layout', $headerB)
        ->assertOk()
        ->assertJsonPath('data.customized', true)
        ->assertJsonPath('data.widgets.0.widget_key', 'cash_balance');

    // Pengguna lain pada perusahaan yang sama tetap mendapat default.
    Sanctum::actingAs($actorB['user'], ['*']);

    getJson('/api/dashboard/layout')
        ->assertOk()
        ->assertJsonPath('data.customized', false)
        ->assertJsonPath('data.widgets.0.widget_key', 'revenue_summary');
});

// --- Pivot BI deterministik -------------------------------------------------------------------

test('pivot sales invoices menghitung matriks sum dan count dengan BCMath serta status terkonfirmasi', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();
    $customer = pivotAnalyticsCustomer($company, $branch, 'Pelanggan Utama');

    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-05', '10.10', 'sent');
    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-10', '20.20', 'sent');
    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-15', '0.10', 'paid');
    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-20', '999.99', 'draft');
    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-25', '500.00', 'cancelled');
    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-02-02', '5.05', 'sent');

    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherCustomer = pivotAnalyticsCustomer($otherCompany, $otherBranch, 'Pelanggan Lain');
    pivotAnalyticsInvoice($otherCompany, $otherBranch, $otherCustomer, $fiscalYear, '2027-01-12', '777.77', 'sent');

    Sanctum::actingAs($actor['user'], ['*']);

    $sum = getJson(pivotAnalyticsUrl())->assertOk()->json('data');

    expect(array_column($sum['rows'], 'key'))->toBe(['2027-01', '2027-02'])
        ->and(array_column($sum['columns'], 'key'))->toBe(['sent', 'paid'])
        ->and($sum['matrix']['2027-01']['sent'])->toBe(bcadd('10.10', '20.20', 2))
        ->and($sum['matrix']['2027-01']['sent'])->toBe('30.30')
        ->and($sum['matrix']['2027-01']['paid'])->toBe('0.10')
        ->and($sum['matrix']['2027-02']['sent'])->toBe('5.05')
        ->and($sum['matrix']['2027-02']['paid'])->toBe('0.00')
        ->and($sum['row_totals']['2027-01'])->toBe('30.40')
        ->and($sum['row_totals']['2027-02'])->toBe('5.05')
        ->and($sum['col_totals']['sent'])->toBe('35.35')
        ->and($sum['col_totals']['paid'])->toBe('0.10')
        ->and($sum['grand_total'])->toBe('35.45')
        ->and($sum['truncated'])->toBeFalse();

    $count = getJson(pivotAnalyticsUrl(['metric' => 'count']))->assertOk()->json('data');

    expect($count['matrix']['2027-01']['sent'])->toBe('2')
        ->and($count['matrix']['2027-01']['paid'])->toBe('1')
        ->and($count['matrix']['2027-02']['sent'])->toBe('1')
        ->and($count['matrix']['2027-02']['paid'])->toBe('0')
        ->and($count['grand_total'])->toBe('4');
});

test('pivot purchase bills memakai dimensi supplier dan metrik count', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();
    $alpha = pivotAnalyticsSupplier($company, $branch, 'Pemasok Alpha');
    $beta = pivotAnalyticsSupplier($company, $branch, 'Pemasok Beta');

    pivotAnalyticsBill($company, $branch, $alpha, $fiscalYear, '2027-01-04', '100.00', 'confirmed');
    pivotAnalyticsBill($company, $branch, $alpha, $fiscalYear, '2027-01-08', '50.00', 'paid');
    pivotAnalyticsBill($company, $branch, $beta, $fiscalYear, '2027-01-09', '25.50', 'confirmed');
    pivotAnalyticsBill($company, $branch, $beta, $fiscalYear, '2027-01-10', '999.00', 'draft');
    pivotAnalyticsBill($company, $branch, $alpha, $fiscalYear, '2027-02-03', '10.00', 'confirmed');
    pivotAnalyticsBill($company, $branch, $beta, $fiscalYear, '2027-02-04', '888.00', 'pending_match_approval');

    Sanctum::actingAs($actor['user'], ['*']);

    $sum = getJson(pivotAnalyticsUrl([
        'dataset' => 'purchase_bills',
        'row_dim' => 'supplier',
        'col_dim' => 'month',
    ]))->assertOk()->json('data');

    expect(array_column($sum['rows'], 'key'))->toBe(['Pemasok Alpha', 'Pemasok Beta'])
        ->and(array_column($sum['columns'], 'key'))->toBe(['2027-01', '2027-02'])
        ->and($sum['matrix']['Pemasok Alpha']['2027-01'])->toBe('150.00')
        ->and($sum['matrix']['Pemasok Alpha']['2027-02'])->toBe('10.00')
        ->and($sum['matrix']['Pemasok Beta']['2027-01'])->toBe('25.50')
        ->and($sum['matrix']['Pemasok Beta']['2027-02'])->toBe('0.00')
        ->and($sum['col_totals']['2027-01'])->toBe('175.50')
        ->and($sum['grand_total'])->toBe('185.50');

    $count = getJson(pivotAnalyticsUrl([
        'dataset' => 'purchase_bills',
        'row_dim' => 'supplier',
        'col_dim' => 'month',
        'metric' => 'count',
    ]))->assertOk()->json('data');

    expect($count['row_totals']['Pemasok Alpha'])->toBe('3')
        ->and($count['row_totals']['Pemasok Beta'])->toBe('1')
        ->and($count['grand_total'])->toBe('4');
});

test('pivot journal lines hanya menghitung jurnal posted dan dimensi account_type', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();
    $revenue = pivotAnalyticsAccount('revenue', 'Pendapatan');
    $expense = pivotAnalyticsAccount('expense', 'Beban');

    pivotAnalyticsJournalLine($company, $branch, $fiscalYear, $revenue, '2027-01-05', '100.00');
    pivotAnalyticsJournalLine($company, $branch, $fiscalYear, $expense, '2027-01-06', '50.50');
    pivotAnalyticsJournalLine($company, $branch, $fiscalYear, $revenue, '2027-02-05', '10.10');
    pivotAnalyticsJournalLine($company, $branch, $fiscalYear, $revenue, '2027-01-07', '999.99', 'draft');

    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    pivotAnalyticsJournalLine($company, $otherBranch, $fiscalYear, $revenue, '2027-01-08', '777.77');

    $otherCompany = Company::factory()->create();
    $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    pivotAnalyticsJournalLine($otherCompany, $otherCompanyBranch, $fiscalYear, $revenue, '2027-01-09', '888.88');

    Sanctum::actingAs($actor['user'], ['*']);

    $sum = getJson(pivotAnalyticsUrl([
        'dataset' => 'journal_lines',
        'row_dim' => 'account_type',
        'col_dim' => 'month',
    ]))->assertOk()->json('data');

    expect(array_column($sum['rows'], 'key'))->toBe(['revenue', 'expense'])
        ->and($sum['matrix']['revenue']['2027-01'])->toBe('100.00')
        ->and($sum['matrix']['revenue']['2027-02'])->toBe('10.10')
        ->and($sum['matrix']['expense']['2027-01'])->toBe('50.50')
        ->and($sum['row_totals']['revenue'])->toBe('110.10')
        ->and($sum['grand_total'])->toBe('160.60');

    $count = getJson(pivotAnalyticsUrl([
        'dataset' => 'journal_lines',
        'row_dim' => 'account_type',
        'col_dim' => 'month',
        'metric' => 'count',
    ]))->assertOk()->json('data');

    expect($count['row_totals']['revenue'])->toBe('2')
        ->and($count['row_totals']['expense'])->toBe('1')
        ->and($count['grand_total'])->toBe('3');
});

test('pivot menolak dataset dimensi metrik dan rentang tanggal tidak valid', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    Sanctum::actingAs($actor['user'], ['*']);

    getJson(pivotAnalyticsUrl(['dataset' => 'users']))->assertStatus(422);
    getJson(pivotAnalyticsUrl(['row_dim' => 'password']))->assertStatus(422);
    getJson(pivotAnalyticsUrl(['col_dim' => 'customer', 'dataset' => 'purchase_bills']))->assertStatus(422);
    getJson(pivotAnalyticsUrl(['metric' => 'avg']))->assertStatus(422);
    getJson(pivotAnalyticsUrl(['date_from' => '2027-02-01', 'date_to' => '2027-01-01']))->assertStatus(422);

    getJson(pivotAnalyticsUrl(['date_from' => '2027-01-01', 'date_to' => '2028-01-10']))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'pivot_analytics.date_range_exceeded');
});

test('pivot membatasi baris maksimal 50 dengan bucket other secara deterministik', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();

    $amounts = [];

    for ($i = 1; $i <= 55; $i++) {
        $name = sprintf('Pelanggan %02d', $i);
        $customer = pivotAnalyticsCustomer($company, $branch, $name);
        $amount = (100 + $i) . '.00';
        $amounts[$name] = $amount;
        pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-10', $amount, 'sent');
    }

    $sorted = $amounts;
    uasort($sorted, static fn (string $a, string $b): int => bccomp($b, $a, 2));

    $expectedTotal = '0.00';
    foreach ($amounts as $amount) {
        $expectedTotal = bcadd($expectedTotal, $amount, 2);
    }

    $expectedOverflow = '0.00';
    foreach (array_slice(array_keys($sorted), 49) as $name) {
        $expectedOverflow = bcadd($expectedOverflow, $sorted[$name], 2);
    }

    Sanctum::actingAs($actor['user'], ['*']);

    $result = getJson(pivotAnalyticsUrl([
        'row_dim' => 'customer',
        'col_dim' => 'status',
    ]))->assertOk()->json('data');

    expect($result['truncated'])->toBeTrue()
        ->and($result['rows'])->toHaveCount(50)
        ->and($result['rows'][0]['key'])->toBe(array_key_first($sorted))
        ->and($result['rows'][49]['key'])->toBe('other')
        ->and($result['row_totals']['other'])->toBe($expectedOverflow)
        ->and($result['grand_total'])->toBe($expectedTotal);
});

test('pivot membatasi kolom maksimal 12 dengan bucket other secara deterministik', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();
    $customer = pivotAnalyticsCustomer($company, $branch, 'Pelanggan Bulanan');

    for ($month = 1; $month <= 13; $month++) {
        $date = sprintf('2027-%02d-10', $month);
        $amount = ($month * 100) . '.00';

        if ($month === 13) {
            $date = '2028-01-01';
        }

        pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, $date, $amount, 'sent');
    }

    Sanctum::actingAs($actor['user'], ['*']);

    $result = getJson(pivotAnalyticsUrl([
        'row_dim' => 'status',
        'col_dim' => 'month',
        'date_from' => '2027-01-01',
        'date_to' => '2028-01-01',
    ]))->assertOk()->json('data');

    expect($result['truncated'])->toBeTrue()
        ->and($result['columns'])->toHaveCount(12)
        ->and($result['columns'][0]['key'])->toBe('2028-01')
        ->and($result['columns'][11]['key'])->toBe('other')
        ->and($result['col_totals']['other'])->toBe('300.00')
        ->and($result['grand_total'])->toBe('9100.00');
});

test('pivot mengisolasi data antar perusahaan dan mengikuti batas cabang pengguna', function () {
    $companyA = Company::factory()->create();
    $branchA1 = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $companyB = Company::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $fiscalYear = FiscalYear::factory()->create();

    $customerA1 = pivotAnalyticsCustomer($companyA, $branchA1, 'Pelanggan A1');
    $customerA2 = pivotAnalyticsCustomer($companyA, $branchA2, 'Pelanggan A2');
    $customerB = pivotAnalyticsCustomer($companyB, $branchB, 'Pelanggan B');

    pivotAnalyticsInvoice($companyA, $branchA1, $customerA1, $fiscalYear, '2027-01-10', '10.00', 'sent');
    pivotAnalyticsInvoice($companyA, $branchA2, $customerA2, $fiscalYear, '2027-01-11', '20.00', 'sent');
    pivotAnalyticsInvoice($companyB, $branchB, $customerB, $fiscalYear, '2027-01-12', '300.00', 'sent');

    $scoped = pivotAnalyticsActor(['financial_dashboard'], $companyA, $branchA1);
    Sanctum::actingAs($scoped['user'], ['*']);

    $ownBranch = getJson(pivotAnalyticsUrl())->assertOk()->json('data');
    expect($ownBranch['grand_total'])->toBe('10.00');

    // Permintaan cabang lain diabaikan untuk pengguna cabang tunggal.
    $forced = getJson(pivotAnalyticsUrl(['branch_id' => $branchA2->id]))->assertOk()->json('data');
    expect($forced['grand_total'])->toBe('10.00');

    $allBranches = pivotAnalyticsActor(
        ['financial_dashboard', 'view_all_branches'],
        $companyA,
        null,
        true,
    );
    Sanctum::actingAs($allBranches['user'], ['*']);

    $unscoped = getJson(pivotAnalyticsUrl())->assertOk()->json('data');
    expect($unscoped['grand_total'])->toBe('30.00');

    $selected = getJson(pivotAnalyticsUrl(['branch_id' => $branchA2->id]))->assertOk()->json('data');
    expect($selected['grand_total'])->toBe('20.00');

    getJson(pivotAnalyticsUrl(['branch_id' => $branchB->id]))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('pivot menolak pengguna tanpa izin financial_dashboard dengan 403', function () {
    $actor = pivotAnalyticsActor();
    Sanctum::actingAs($actor['user'], ['*']);

    getJson(pivotAnalyticsUrl())->assertStatus(403);
});

test('pivot CSV export menetralkan formula injection pada label teks', function () {
    $actor = pivotAnalyticsActor(['financial_dashboard']);
    $company = $actor['company'];
    $branch = $actor['branch'];
    $fiscalYear = FiscalYear::factory()->create();
    $customer = pivotAnalyticsCustomer($company, $branch, '=1+1');

    pivotAnalyticsInvoice($company, $branch, $customer, $fiscalYear, '2027-01-10', '12.50', 'sent');

    Sanctum::actingAs($actor['user'], ['*']);

    $response = getJson('/api/analytics/pivot/export?' . http_build_query([
        'dataset' => 'sales_invoices',
        'row_dim' => 'customer',
        'col_dim' => 'status',
        'metric' => 'sum',
        'date_from' => '2027-01-01',
        'date_to' => '2027-01-31',
    ]));

    $response->assertOk();

    expect((string) $response->headers->get('content-type'))->toContain('text/csv')
        ->and((string) $response->headers->get('content-disposition'))->toContain('attachment');

    $content = (string) $response->getContent();

    expect($content)->toContain("'=1+1")
        ->and($content)->toContain('12.50')
        ->and($content)->not->toContain("\n=1+1");
});
