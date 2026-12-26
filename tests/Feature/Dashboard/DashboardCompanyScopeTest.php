<?php

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('dashboard');

/**
 * Pelanggan, pemasok, dan aset milik $branch; karyawan ditambah terpisah karena pengguna uji juga karyawan.
 */
function dcsSeed(Branch $branch, int $customers, int $suppliers, int $assets): void
{
    $owner = ['company_id' => $branch->company_id, 'branch_id' => $branch->id];

    Customer::factory()->count($customers)->create($owner);
    Supplier::factory()->count($suppliers)->create($owner);
    Asset::factory()->count($assets)->create([...$owner, 'employee_id' => null, 'supplier_id' => null]);
}

function dcsEmployees(Branch $branch, int $count): void
{
    Employee::factory()->count($count)->create()->each(fn (Employee $employee) => Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
    ]));
}

/**
 * @param  array<string, string>  $headers
 * @return array{customers: int, employees: int, suppliers: int, assets: int}
 */
function dcsTotals(array $headers = []): array
{
    return getJson('/api/dashboard', $headers)->assertOk()->json('data.totals');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);

    dcsSeed($this->branchA, customers: 1, suppliers: 2, assets: 3);
    dcsSeed($this->branchB, customers: 4, suppliers: 5, assets: 6);
    dcsEmployees($this->branchA, 2);
    dcsEmployees($this->branchB, 7);
});

test('semua angka hanya menghitung perusahaan aktif', function () {
    // Karyawan bertambah satu: pengguna yang sedang masuk.
    Sanctum::actingAs(createCompanyUser($this->companyA));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3]);

    Sanctum::actingAs(createCompanyUser($this->companyB));
    expect(dcsTotals())->toBe(['customers' => 4, 'employees' => 8, 'suppliers' => 5, 'assets' => 6]);
});

test('pemegang view_all_companies melihat angka perusahaan yang dipilih', function () {
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['view_all_companies']));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3])
        ->and(dcsTotals($companyB))->toBe(['customers' => 4, 'employees' => 7, 'suppliers' => 5, 'assets' => 6]);

    Sanctum::actingAs(createCompanyUser($this->companyA));
    getJson('/api/dashboard', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('data lama tanpa perusahaan dihitung di perusahaan default', function () {
    Customer::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Supplier::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Asset::query()->where('company_id', $this->companyB->id)->update(['company_id' => null]);
    Employee::factory()->create();

    Sanctum::actingAs(createCompanyUser($this->companyA));
    expect(dcsTotals())->toBe(['customers' => 5, 'employees' => 4, 'suppliers' => 7, 'assets' => 9]);

    Sanctum::actingAs(createCompanyUser($this->companyB));
    expect(dcsTotals())->toBe(['customers' => 0, 'employees' => 8, 'suppliers' => 0, 'assets' => 0]);
});

test('batas cabang tetap berlaku di dalam perusahaan', function () {
    $otherBranchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    dcsSeed($otherBranchA, customers: 8, suppliers: 8, assets: 8);
    dcsEmployees($otherBranchA, 8);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, []));
    expect(dcsTotals())->toBe(['customers' => 1, 'employees' => 3, 'suppliers' => 2, 'assets' => 3]);
});

test('widget ringkasan operasional dibatasi cabang pengguna sama seperti totals', function () {
    $otherBranchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $fiscalYear = FiscalYear::factory()->create();
    $customerA = Customer::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $this->branchA->id]);
    $supplierA = Supplier::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $this->branchA->id]);

    $warehouseA = Warehouse::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $this->branchA->id]);
    $warehouseOther = Warehouse::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $otherBranchA->id]);

    foreach ([[$this->branchA, $warehouseA, 1], [$otherBranchA, $warehouseOther, 5]] as [$branch, $warehouse, $multiplier]) {
        CustomerInvoice::factory()->create([
            'customer_id' => $customerA->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'sent',
            'amount_due' => 100 * $multiplier,
        ]);
        SupplierBill::factory()->create([
            'supplier_id' => $supplierA->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'confirmed',
            'amount_due' => 200 * $multiplier,
        ]);
        PurchaseOrder::factory()->create([
            'company_id' => $this->companyA->id,
            'supplier_id' => $supplierA->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'confirmed',
        ]);
        Product::factory()->create([
            'company_id' => $this->companyA->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);
    }

    SalesOrder::factory()->create([
        'company_id' => $this->companyA->id,
        'customer_id' => $customerA->id,
        'branch_id' => $this->branchA->id,
        'order_date' => now()->toDateString(),
        'status' => 'confirmed',
    ]);
    SalesOrder::factory()->create([
        'company_id' => $this->companyA->id,
        'customer_id' => $customerA->id,
        'branch_id' => $otherBranchA->id,
        'order_date' => now()->toDateString(),
        'status' => 'confirmed',
    ]);

    foreach ([[$this->branchA, 1], [$otherBranchA, 4]] as [$branch, $count]) {
        JournalEntry::factory()->count($count)->create([
            'company_id' => $this->companyA->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => now()->toDateString(),
        ]);
    }

    $user = CreatesBranchScopedUser::make($this->branchA->id, [
        'customer_invoice',
        'supplier_bill',
        'purchase_order',
        'sales_order',
        'stock_monitor',
        'journal_entry',
    ]);
    Sanctum::actingAs($user);

    $widgets = getJson('/api/dashboard')->assertOk()->json('data.widgets');

    expect($widgets['ar_overview']['open_invoices'])->toBe(1)
        ->and((int) $widgets['ar_overview']['amount_due'])->toBe(100)
        ->and($widgets['ap_overview']['open_bills'])->toBe(1)
        ->and((int) $widgets['ap_overview']['amount_due'])->toBe(200)
        ->and($widgets['purchasing_overview']['open_orders'])->toBe(1)
        ->and($widgets['inventory_overview']['active_products'])->toBe(1)
        ->and($widgets['sales_overview']['month_orders'])->toBe(1)
        ->and($widgets['finance_overview']['posted_count'])->toBe(1);
});

test('widget piutang dan penjualan hanya menghitung perusahaan aktif', function () {
    $customerA = Customer::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $this->branchA->id]);
    $customerB = Customer::factory()->create(['company_id' => $this->companyB->id, 'branch_id' => $this->branchB->id]);
    $fy = FiscalYear::factory()->create();

    foreach ([[$customerA, $this->branchA, 2], [$customerB, $this->branchB, 4]] as [$customer, $branch, $count]) {
        CustomerInvoice::factory()->count($count)->create([
            'customer_id' => $customer->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fy->id,
            'status' => 'sent',
            'amount_due' => 500,
        ]);
    }

    Sanctum::actingAs(createCompanyUser($this->companyA, ['customer_invoice']));
    expect(getJson('/api/dashboard')->json('data.widgets.ar_overview.open_invoices'))->toBe(2);

    Sanctum::actingAs(createCompanyUser($this->companyB, ['customer_invoice']));
    expect(getJson('/api/dashboard')->json('data.widgets.ar_overview.open_invoices'))->toBe(4);
});
