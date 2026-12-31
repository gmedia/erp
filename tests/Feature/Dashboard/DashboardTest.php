<?php

namespace Tests\Feature\Dashboard;

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('dashboard');

describe('Dashboard', function () {
    test('authenticated user can see totals on dashboard', function () {
        $user = User::factory()->create();
        Sanctum::actingAs($user, ['*']);

        Customer::factory()->count(2)->create();
        Employee::factory()->count(3)->create();
        Supplier::factory()->count(4)->create();
        Asset::factory()
            ->count(5)
            ->state([
                'employee_id' => null,
                'supplier_id' => null,
            ])
            ->create();

        $response = getJson('/api/dashboard');

        $response->assertOk()->assertJsonFragment([
            'customers' => 2,
            'employees' => 3,
            'suppliers' => 4,
            'assets' => 5,
        ]);

        $response->assertJsonStructure([
            'data' => [
                'totals' => ['customers', 'employees', 'suppliers', 'assets'],
                'widgets',
                'shortcuts',
            ],
        ]);
        expect(array_keys($response->json('data.totals')))->toBe(['customers', 'employees', 'suppliers', 'assets']);
    });

    test('user without permissions only receives pending approvals widget and shortcut', function () {
        $user = createTestUserWithPermissions([]);
        Sanctum::actingAs($user, ['*']);

        $response = getJson('/api/dashboard')->assertOk();

        expect(array_keys($response->json('data.totals')))->toBe(['customers', 'employees', 'suppliers', 'assets'])
            ->and(array_keys($response->json('data.widgets')))->toBe(['pending_approvals'])
            ->and($response->json('data.widgets.pending_approvals'))->toBe(['count' => 0, 'href' => '/my-approvals'])
            ->and(array_column($response->json('data.shortcuts'), 'key'))->toBe(['my-approvals']);
    });

    test('widgets and shortcuts differ by actual permission names and never query unpermitted tables', function () {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $companyId = (int) $company->id;
        $fiscalYear = FiscalYear::factory()->create();
        $supplier = Supplier::factory()->create(['company_id' => $companyId, 'branch_id' => $branch->id]);
        $customer = Customer::factory()->create(['company_id' => $companyId, 'branch_id' => $branch->id]);

        CustomerInvoice::factory()->create([
            'customer_id' => $customer->id,
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'sent',
            'amount_due' => '1250.00',
        ]);
        SupplierBill::factory()->create([
            'supplier_id' => $supplier->id,
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'confirmed',
            'amount_due' => '2300.00',
        ]);

        $userA = createCompanyUser($company, ['customer', 'stock_monitor']);
        $userB = createCompanyUser($company, ['journal_entry']);

        $sqlLog = [];
        DB::listen(function ($query) use (&$sqlLog): void {
            $sqlLog[] = $query->sql;
        });

        Sanctum::actingAs($userA, ['*']);
        $sqlLog = [];
        $responseA = getJson('/api/dashboard')->assertOk();
        $sqlA = implode("\n", $sqlLog);

        expect(array_keys($responseA->json('data.widgets')))->toBe(['pending_approvals', 'inventory_overview'])
            ->and($responseA->json('data.widgets.ar_overview'))->toBeNull()
            ->and($responseA->json('data.widgets.ap_overview'))->toBeNull()
            ->and($responseA->json('data.widgets.finance_overview'))->toBeNull()
            ->and(array_column($responseA->json('data.shortcuts'), 'key'))->toBe(['my-approvals', 'stock-monitor', 'customers'])
            ->and($sqlA)->not->toContain('supplier_bills')
            ->and($sqlA)->not->toContain('purchase_orders')
            ->and($sqlA)->not->toContain('journal_entry_lines')
            ->and($sqlA)->not->toContain('journal_entries')
            ->and($sqlA)->not->toContain('customer_invoices')
            ->and($responseA->json('data.totals'))->toHaveKeys(['customers', 'employees', 'suppliers', 'assets']);

        Sanctum::actingAs($userB, ['*']);
        $sqlLog = [];
        $responseB = getJson('/api/dashboard')->assertOk();
        $sqlB = implode("\n", $sqlLog);

        expect(array_keys($responseB->json('data.widgets')))->toBe(['pending_approvals', 'finance_overview'])
            ->and($responseB->json('data.widgets.ar_overview'))->toBeNull()
            ->and($responseB->json('data.widgets.ap_overview'))->toBeNull()
            ->and($responseB->json('data.widgets.purchasing_overview'))->toBeNull()
            ->and(array_column($responseB->json('data.shortcuts'), 'key'))->toBe(['my-approvals', 'journal-entries'])
            ->and($sqlB)->not->toContain('supplier_bills')
            ->and($sqlB)->not->toContain('purchase_orders')
            ->and($sqlB)->not->toContain('customer_invoices')
            ->and($sqlB)->not->toContain('journal_entry_lines')
            ->and($sqlB)->toContain('journal_entries');
    });

    test('finance overview computes lightweight current month journal counts and report hrefs follow permissions', function () {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
        $user = createCompanyUser($company, ['income_statement_report']);
        $companyId = (int) $company->id;
        $branch = Branch::factory()->create(['company_id' => $companyId]);
        $fiscalYear = FiscalYear::factory()->create([
            'name' => 'FY-' . now()->year . '-' . uniqid(),
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
        ]);

        JournalEntry::factory()->count(2)->create([
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => now()->toDateString(),
        ]);
        JournalEntry::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'draft',
            'entry_date' => now()->toDateString(),
        ]);
        // Another month in the same year, set on the 1st so month-length overflow cannot keep it in the current month.
        $otherMonthDate = now()->startOfMonth()->month(now()->month === 1 ? 2 : 1)->toDateString();

        JournalEntry::factory()->create([
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => $otherMonthDate,
        ]);

        Sanctum::actingAs($user, ['*']);
        $response = getJson('/api/dashboard')->assertOk();
        $finance = $response->json('data.widgets.finance_overview');

        expect($finance['posted_count'])->toBe(2)
            ->and($finance['draft_count'])->toBe(1)
            ->and($finance['href'])->toBe('/reports/income-statement');
    });

    test('module widgets compute open counts and link to real module pages', function () {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $warehouse = Warehouse::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
        ]);
        $supplier = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

        PurchaseOrder::factory()->count(2)->create([
            'company_id' => $company->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'confirmed',
        ]);
        PurchaseOrder::factory()->create([
            'company_id' => $company->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'closed',
        ]);
        SalesOrder::factory()->create([
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'order_date' => now()->toDateString(),
            'status' => 'confirmed',
        ]);
        Product::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'active']);
        Product::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id, 'status' => 'inactive']);

        $user = createCompanyUser($company, [
            'purchase_order',
            'sales_order',
            'stock_monitor',
            'supplier_bill',
            'ap_outstanding_report',
            'customer_invoice',
        ]);
        Sanctum::actingAs($user, ['*']);

        $widgets = getJson('/api/dashboard')->assertOk()->json('data.widgets');

        expect($widgets['purchasing_overview']['open_orders'])->toBe(2)
            ->and($widgets['purchasing_overview']['href'])->toBe('/purchase-orders')
            ->and($widgets['sales_overview']['month_orders'])->toBe(1)
            ->and($widgets['sales_overview']['confirmed_orders'])->toBe(1)
            ->and($widgets['inventory_overview']['active_products'])->toBe(1)
            ->and($widgets['ap_overview']['open_bills'])->toBe(0)
            ->and($widgets['ar_overview']['href'])->toBe('/customer-invoices');
    });
});
