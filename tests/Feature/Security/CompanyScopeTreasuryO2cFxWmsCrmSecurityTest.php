<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CashAdvance;
use App\Models\CashFlowForecastAdjustment;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\ExpenseClaim;
use App\Models\FiscalYear;
use App\Models\FxRevaluation;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\LandedCost;
use App\Models\Permission;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Warehouse;
use Database\Factories\CashAdvanceFactory;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('company-scope-security');

beforeEach(function () {
    // Dana kas kecil membutuhkan akun GL kas (11120) dari COA aktif; setiap test mandiri.
    $this->seed(CoaSeeder::class);
});

/**
 * Akun kas kecil (11120) dari COA aktif.
 */
function cssCashAccountId(): int
{
    return (int) Account::query()
        ->whereHas('coaVersion', fn ($query) => $query->where('name', 'COA 2026 Enhanced'))
        ->where('code', '11120')
        ->value('id');
}

/**
 * Perusahaan default (A, dipakai fallback resolver) dan perusahaan kedua (B).
 *
 * @return array{0: Company, 1: Company}
 */
function cssCompanies(): array
{
    $a = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();

    return [$a, Company::factory()->create()];
}

/**
 * Pengguna ber-employment di $company. $branch null = tanpa cabang (cocok untuk view_all_branches);
 * $branch terisi = user satu cabang.
 *
 * @param  array<int, string>  $permissions
 */
function cssUser(Company $company, array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Daftar izin dasar + turunannya (lihat/ubah/hapus/buat) + view_all_branches (TANPA view_all_companies).
 *
 * @return array<int, string>
 */
function cssPermissions(string $permission): array
{
    return [$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete", 'view_all_branches'];
}

/**
 * Kunci publik (ulid, fallback id) setiap baris daftar.
 *
 * @return array<int, string>
 */
function cssKeys(string $url, array $headers = []): array
{
    return collect(getJson($url, $headers)->assertOk()->json('data'))
        ->map(fn (array $row): string => (string) ($row['ulid'] ?? $row['id']))
        ->all();
}

function cssWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id]);
}

function cssSalesOrder(Company $company, Branch $branch): SalesOrder
{
    return SalesOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
    ]);
}

function cssDeliveryOrder(Company $company, Branch $branch): DeliveryOrder
{
    $order = cssSalesOrder($company, $branch);

    return DeliveryOrder::query()->create([
        'delivery_number' => 'DO-CSS-' . strtoupper(substr(md5((string) microtime(true) . $branch->id), 0, 8)),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
        'branch_id' => $branch->id,
        'warehouse_id' => cssWarehouse($branch)->id,
        'company_id' => $company->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'delivery_date' => now()->toDateString(),
        'status' => DeliveryOrder::STATUS_DRAFT,
    ]);
}

describe('Treasury, O2C, FX, WMS, CRM: user view_all_branches tanpa view_all_companies terkunci pada perusahaannya', function () {
    it('index hanya memuat perusahaan aktif; show/destroy record perusahaan lain 403 tanpa mutasi', function (string $permission, string $path, Closure $make) {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $recordA = $make($companyA, $branchA);
        $recordB = $make($companyB, $branchB);
        expect((int) $recordA->company_id)->toBe($companyA->id)
            ->and((int) $recordB->company_id)->toBe($companyB->id);

        Sanctum::actingAs(cssUser($companyA, cssPermissions($permission)));

        $keys = cssKeys("/api/{$path}?per_page=100");
        expect($keys)->toContain((string) $recordA->getRouteKey())
            ->not->toContain((string) $recordB->getRouteKey());

        getJson("/api/{$path}/{$recordA->getRouteKey()}")->assertOk();
        getJson("/api/{$path}/{$recordB->getRouteKey()}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/{$path}/{$recordB->getRouteKey()}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect($recordB::query()->whereKey($recordB->getKey())->exists())->toBeTrue();

        // Header perusahaan lain tanpa view_all_companies ditolak seragam.
        getJson("/api/{$path}", ['X-Company-Id' => (string) $companyB->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        // Kontrol positif: view_all_companies + X-Company-Id memperlihatkan hanya milik B.
        Sanctum::actingAs(cssUser($companyA, [...cssPermissions($permission), 'view_all_companies']));
        $keysB = cssKeys("/api/{$path}?per_page=100", ['X-Company-Id' => (string) $companyB->id]);
        expect($keysB)->toContain((string) $recordB->getRouteKey())
            ->not->toContain((string) $recordA->getRouteKey());
    })->with([
        'CashAdvance' => ['cash_advance', 'cash-advances', fn (Company $c, Branch $b) => CashAdvance::factory()->create([
            'employee_id' => CashAdvanceFactory::employeeWithBranch($b)->id,
            'branch_id' => $b->id,
            'company_id' => $c->id,
        ])],
        'ExpenseClaim' => ['expense_claim', 'expense-claims', fn (Company $c, Branch $b) => ExpenseClaim::factory()->create([
            'employee_id' => CashAdvanceFactory::employeeWithBranch($b)->id,
            'branch_id' => $b->id,
            'company_id' => $c->id,
        ])],
        'PettyCashFund' => ['petty_cash', 'petty-cash-funds', fn (Company $c, Branch $b) => PettyCashFund::factory()->create([
            'branch_id' => $b->id,
            'company_id' => $c->id,
            'gl_account_id' => cssCashAccountId(),
        ])],
        'SalesOrder' => ['sales_order', 'sales-orders', fn (Company $c, Branch $b) => cssSalesOrder($c, $b)],
        'DeliveryOrder' => ['delivery_order', 'delivery-orders', fn (Company $c, Branch $b) => cssDeliveryOrder($c, $b)],
        'SalesReturn' => ['sales_return', 'sales-returns', fn (Company $c, Branch $b) => SalesReturn::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $b->id])->id,
            'warehouse_id' => cssWarehouse($b)->id,
        ])],
        'SalesQuotation' => ['sales_quotation', 'sales-quotations', fn (Company $c, Branch $b) => SalesQuotation::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $b->id])->id,
        ])],
        'FxRevaluation' => ['fx_revaluation', 'fx-revaluations', fn (Company $c, Branch $b) => FxRevaluation::query()->create([
            'revaluation_number' => 'FXR-CSS-' . strtoupper(substr(md5((string) microtime(true) . $b->id), 0, 8)),
            'company_id' => $c->id,
            'branch_id' => $b->id,
            'revaluation_date' => now()->toDateString(),
            'status' => FxRevaluation::STATUS_DRAFT,
        ])],
        'ExchangeRate' => ['exchange_rate', 'exchange-rates', fn (Company $c, Branch $b) => ExchangeRate::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
        ])],
        'LandedCost' => ['landed_cost', 'landed-costs', fn (Company $c, Branch $b) => LandedCost::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
        ])],
        'CrmLead' => ['crm_lead', 'crm-leads', fn (Company $c, Branch $b) => CrmLead::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
        ])],
        'CrmOpportunity' => ['crm_opportunity', 'crm-opportunities', fn (Company $c, Branch $b) => CrmOpportunity::factory()->create([
            'company_id' => $c->id,
            'branch_id' => $b->id,
        ])],
        'CrmActivity' => ['crm_activity', 'crm-activities', fn (Company $c, Branch $b) => CrmActivity::factory()
            ->forLead(CrmLead::factory()->create(['company_id' => $c->id, 'branch_id' => $b->id]))
            ->create(['company_id' => $c->id])],
    ]);

    it('PettyCashTransaction, ProductLot, dan ProductSerial: index, show, dan ubah lintas perusahaan ditolak', function (string $permission, string $path, Closure $make) {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $recordA = $make($companyA, $branchA);
        $recordB = $make($companyB, $branchB);

        Sanctum::actingAs(cssUser($companyA, cssPermissions($permission)));

        $keys = cssKeys("/api/{$path}?per_page=100");
        expect($keys)->toContain((string) $recordA->getRouteKey())
            ->not->toContain((string) $recordB->getRouteKey());

        getJson("/api/{$path}/{$recordA->getRouteKey()}")->assertOk();
        getJson("/api/{$path}/{$recordB->getRouteKey()}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/{$path}/{$recordB->getRouteKey()}", ['notes' => 'Diubah lintas perusahaan'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    })->with([
        'PettyCashTransaction' => ['petty_cash', 'petty-cash-transactions', fn (Company $c, Branch $b) => PettyCashTransaction::factory()->create([
            'petty_cash_fund_id' => PettyCashFund::factory()->create(['branch_id' => $b->id, 'company_id' => $c->id, 'gl_account_id' => cssCashAccountId()])->id,
            'branch_id' => $b->id,
            'company_id' => $c->id,
        ])],
        'ProductLot' => ['product_lot', 'product-lots', fn (Company $c, Branch $b) => ProductLot::factory()->create([
            'branch_id' => $b->id,
            'company_id' => $c->id,
            'warehouse_id' => cssWarehouse($b)->id,
        ])],
        'ProductSerial' => ['product_serial', 'product-serials', fn (Company $c, Branch $b) => ProductSerial::factory()->create([
            'branch_id' => $b->id,
            'company_id' => $c->id,
            'warehouse_id' => cssWarehouse($b)->id,
        ])],
    ]);

    it('payload tulis yang merujuk record perusahaan lain ditolak 403 tanpa membuat data', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $fundB = PettyCashFund::factory()->create(['branch_id' => $branchB->id, 'company_id' => $companyB->id, 'gl_account_id' => cssCashAccountId()]);
        $employeeB = CashAdvanceFactory::employeeWithBranch($branchB);

        Sanctum::actingAs(cssUser($companyA, [
            ...cssPermissions('petty_cash'),
            ...cssPermissions('cash_advance'),
            ...cssPermissions('sales_return'),
        ]));

        postJson('/api/petty-cash-transactions', ['petty_cash_fund_id' => $fundB->id, 'amount' => '1000.00'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/cash-advances', ['employee_id' => $employeeB->id, 'amount' => '1000.00'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/petty-cash-funds', ['branch_id' => $branchB->id, 'code' => 'KK-LINTAS', 'name' => 'Lintas'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $deliveryB = cssDeliveryOrder($companyB, $branchB);
        postJson('/api/sales-returns', ['delivery_order_id' => $deliveryB->ulid])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect(PettyCashTransaction::query()->where('petty_cash_fund_id', $fundB->id)->count())->toBe(0)
            ->and(SalesReturn::query()->count())->toBe(0);
    });

    it('petty_cash_fund_id bentuk koersif (true, 1.0, "+id") dari user perusahaan B ditolak tanpa membuat data', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        // id 1 eksplisit: boolean `true` dipaksa DB menjadi 1, jadi dana #1 milik perusahaan A harus ada.
        $fundA = PettyCashFund::factory()->create(['id' => 1, 'branch_id' => $branchA->id, 'company_id' => $companyA->id, 'gl_account_id' => cssCashAccountId()]);

        Sanctum::actingAs(cssUser($companyB, cssPermissions('petty_cash')));

        $forms = ['true' => true, 'float' => (float) $fundA->id, 'signed' => "+{$fundA->id}"];

        foreach ($forms as $label => $value) {
            postJson('/api/petty-cash-transactions', [
                'petty_cash_fund_id' => $value,
                'type' => PettyCashTransaction::TYPE_DISBURSEMENT,
                'transaction_date' => '2026-03-01',
                'amount' => '1000.00',
                'description' => 'Pembelian alat tulis',
            ], [], JSON_PRESERVE_ZERO_FRACTION)->assertForbidden("petty_cash_fund_id {$label} lolos")
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        // Kontrol same-company: bentuk koersif yang sama tetap ditolak validasi (422), bukan 403.
        // Membuktikan 403 di atas berasal dari scope perusahaan, bukan dari tipe data saja.
        Sanctum::actingAs(cssUser($companyA, cssPermissions('petty_cash')));

        foreach ($forms as $label => $value) {
            postJson('/api/petty-cash-transactions', [
                'petty_cash_fund_id' => $value,
                'type' => PettyCashTransaction::TYPE_DISBURSEMENT,
                'transaction_date' => '2026-03-01',
                'amount' => '1000.00',
                'description' => 'Pembelian alat tulis',
            ], [], JSON_PRESERVE_ZERO_FRACTION)
                ->assertUnprocessable("petty_cash_fund_id {$label} same-company lolos")
                ->assertJsonValidationErrors(['petty_cash_fund_id']);
        }

        expect(PettyCashTransaction::query()->where('petty_cash_fund_id', $fundA->id)->count())->toBe(0);
    });
});

describe('Cash Flow Forecast & Adjustment: batas perusahaan', function () {
    it('adjustment branch_id NULL milik perusahaan lain tidak bocor ke view_all_branches maupun user satu cabang', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);

        $payload = fn (Company $company, string $description): array => [
            'branch_id' => null,
            'company_id' => $company->id,
            'scenario' => 'base',
            'direction' => 'inflow',
            'category' => 'other',
            'expected_date' => now()->addDays(5)->toDateString(),
            'currency' => 'IDR',
            'amount' => '777000.00',
            'description' => $description,
            'is_active' => true,
        ];
        $globalA = CashFlowForecastAdjustment::query()->create($payload($companyA, 'Penyesuaian global A'));
        $globalB = CashFlowForecastAdjustment::query()->create($payload($companyB, 'Penyesuaian global B'));

        foreach ([cssUser($companyA, cssPermissions('cash_flow_forecast_report')), cssUser($companyA, ['cash_flow_forecast_report'], $branchA)] as $user) {
            Sanctum::actingAs($user);

            $keys = cssKeys('/api/cash-flow-forecast-adjustments?per_page=100');
            expect($keys)->toContain((string) $globalA->ulid)->not->toContain((string) $globalB->ulid);

            getJson("/api/cash-flow-forecast-adjustments/{$globalB->ulid}")
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

            $forecast = getJson('/api/reports/cash-flow-forecast?scenario=base&horizon_days=30')->assertOk()->json('data.drilldown_items');
            $labels = collect($forecast)->pluck('label')->all();
            expect($labels)->toContain('Penyesuaian global A')->not->toContain('Penyesuaian global B');
        }

        Sanctum::actingAs(cssUser($companyA, [...cssPermissions('cash_flow_forecast_report')]));
        deleteJson("/api/cash-flow-forecast-adjustments/{$globalB->ulid}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect(CashFlowForecastAdjustment::query()->whereKey($globalB->id)->exists())->toBeTrue();

        getJson('/api/reports/cash-flow-forecast', ['X-Company-Id' => (string) $companyB->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

describe('Aging Dashboard: batas perusahaan', function () {
    it('piutang perusahaan lain tidak ikut dihitung dan daftar cabang hanya milik perusahaan aktif', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        CustomerInvoice::factory()->create([
            'branch_id' => $branchB->id,
            'company_id' => $companyB->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $branchB->id])->id,
            'invoice_date' => now()->subDays(40)->toDateString(),
            'due_date' => now()->subDays(10)->toDateString(),
            'status' => 'overdue',
            'currency' => 'IDR',
            'grand_total' => '9000000.00',
            'amount_received' => '0.00',
            'amount_due' => '9000000.00',
        ]);

        Sanctum::actingAs(cssUser($companyA, cssPermissions('aging_dashboard')));
        $data = getJson('/api/aging-dashboard')->assertOk()->json();
        expect($data['ar_summary']['invoice_count'])->toBe(0)
            ->and((float) $data['ar_summary']['total_outstanding'])->toBe(0.0)
            ->and(collect($data['branches'])->pluck('id')->all())->toContain($branchA->id)->not->toContain($branchB->id);

        getJson('/api/aging-dashboard', ['X-Company-Id' => (string) $companyB->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        // Kontrol positif: pengguna dengan view_all_companies melihat piutang B.
        Sanctum::actingAs(cssUser($companyA, [...cssPermissions('aging_dashboard'), 'view_all_companies']));
        $dataB = getJson('/api/aging-dashboard', ['X-Company-Id' => (string) $companyB->id])->assertOk()->json();
        expect($dataB['ar_summary']['invoice_count'])->toBe(1);
    });
});

describe('WMS Barcode Lookup: batas perusahaan', function () {
    it('produk, lot, dan serial perusahaan lain (termasuk produk branch_id NULL) tidak ditemukan', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $productB = Product::factory()->create(['branch_id' => null, 'company_id' => $companyB->id, 'code' => 'BRC-PRD-B']);
        $productA = Product::factory()->create(['branch_id' => null, 'company_id' => $companyA->id, 'code' => 'BRC-PRD-A']);
        ProductLot::factory()->create([
            'branch_id' => $branchB->id,
            'company_id' => $companyB->id,
            'warehouse_id' => cssWarehouse($branchB)->id,
            'lot_number' => 'LOT-CSS-B',
        ]);
        ProductSerial::factory()->create([
            'branch_id' => $branchB->id,
            'company_id' => $companyB->id,
            'warehouse_id' => cssWarehouse($branchB)->id,
            'serial_number' => 'SN-CSS-B',
        ]);

        foreach ([
            'view_all_branches' => cssUser($companyA, ['product_lot', 'view_all_branches']),
            'single branch' => cssUser($companyA, ['product_lot'], $branchA),
        ] as $label => $user) {
            Sanctum::actingAs($user);

            foreach (['BRC-PRD-B', 'LOT-CSS-B', 'SN-CSS-B'] as $code) {
                getJson('/api/wms/barcode-lookup?code=' . $code)
                    ->assertNotFound("{$label}: {$code} bocor lintas perusahaan");
            }

            getJson('/api/wms/barcode-lookup?code=BRC-PRD-A')
                ->assertOk()
                ->assertJsonPath('data.match_type', 'product')
                ->assertJsonPath('data.product.id', $productA->id);
        }

        expect($productB->company_id)->toBe($companyB->id);
    });
});

describe('Kurs & revaluasi: batas perusahaan pada preview/store', function () {
    it('kurs perusahaan lain tidak terlihat oleh user perusahaan A', function () {
        [$companyA, $companyB] = cssCompanies();
        $rateB = ExchangeRate::factory()->create(['company_id' => $companyB->id, 'branch_id' => null]);
        $rateA = ExchangeRate::factory()->create(['company_id' => $companyA->id, 'branch_id' => null]);

        Sanctum::actingAs(cssUser($companyA, cssPermissions('exchange_rate')));

        $keys = cssKeys('/api/exchange-rates?per_page=100');
        expect($keys)->toContain((string) $rateA->ulid)->not->toContain((string) $rateB->ulid);
        putJson("/api/exchange-rates/{$rateB->ulid}", ['notes' => 'Diubah lintas perusahaan'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

/**
 * Kurs penutup global USD (company_id null) agar berlaku bagi kedua perusahaan.
 */
function cssUsdRate(string $rate, string $date): void
{
    Currency::query()->firstOrCreate(
        ['code' => 'USD'],
        ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true],
    );

    ExchangeRate::query()->create([
        'company_id' => null,
        'branch_id' => null,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate' => $rate,
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'effective_from' => $date,
        'effective_to' => null,
        'is_active' => true,
    ]);
}

/**
 * Faktur AR + tagihan AP valas terbuka di cabang/perusahaan tertentu.
 *
 * @return array{invoice: CustomerInvoice, bill: SupplierBill}
 */
function cssOpenFxDocuments(Company $company, Branch $branch): array
{
    $fiscalYear = FiscalYear::query()->first() ?? FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id])->id,
        'currency' => 'USD',
        'exchange_rate' => '15000',
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    $bill = SupplierBill::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'supplier_id' => Supplier::factory()->create(['branch_id' => $branch->id])->id,
        'currency' => 'USD',
        'exchange_rate' => '15000',
        'bill_date' => '2026-03-01',
        'grand_total' => '50.00',
        'amount_due' => '50.00',
        'status' => 'confirmed',
    ]);

    return ['invoice' => $invoice, 'bill' => $bill];
}

describe('FX revaluation global: kalkulator & duplikat terkunci pada perusahaan aktif', function () {
    it('preview/store branch_id null tidak memuat faktur & tagihan perusahaan B dan revaluasi B tidak memblokir A', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        cssUsdRate('16000', '2026-03-01');

        $docsA = cssOpenFxDocuments($companyA, $branchA);
        $docsB = cssOpenFxDocuments($companyB, $branchB);
        $permissions = [...cssPermissions('fx_revaluation'), 'fx_revaluation.post', 'fx_revaluation.reverse'];
        $payload = ['revaluation_date' => '2026-03-31', 'branch_id' => null];

        // Revaluasi global perusahaan B lebih dulu: tidak boleh memblokir perusahaan A.
        Sanctum::actingAs(cssUser($companyB, $permissions));
        postJson('/api/fx-revaluations', $payload)->assertCreated();

        Sanctum::actingAs(cssUser($companyA, $permissions));

        $expectedIds = ['ar_invoice:' . $docsA['invoice']->id, 'ap_bill:' . $docsA['bill']->id];
        $foreignIds = ['ar_invoice:' . $docsB['invoice']->id, 'ap_bill:' . $docsB['bill']->id];

        $preview = postJson('/api/fx-revaluations/preview', $payload)->assertOk();
        $previewIds = collect($preview->json('data.lines'))->map(fn (array $line): string => $line['source_type'] . ':' . $line['source_id'])->all();
        expect($previewIds)->toEqualCanonicalizing($expectedIds)
            ->and(array_intersect($previewIds, $foreignIds))->toBe([]);

        $store = postJson('/api/fx-revaluations', $payload)->assertCreated();
        $storedIds = collect($store->json('data.lines'))->map(fn (array $line): string => $line['source_type'] . ':' . $line['source_id'])->all();
        expect($storedIds)->toEqualCanonicalizing($expectedIds)
            ->and(array_intersect($storedIds, $foreignIds))->toBe([]);

        // Duplikat dalam perusahaan yang sama tetap ditolak.
        postJson('/api/fx-revaluations', $payload)
            ->assertStatus(422)->assertJsonPath('error_code', 'fx.revaluation_duplicate_open');

        expect(FxRevaluation::query()->where('company_id', $companyA->id)->count())->toBe(1)
            ->and(FxRevaluation::query()->where('company_id', $companyB->id)->count())->toBe(1);
    });
});

describe('Kurs resolve: branch_id perusahaan lain ditolak', function () {
    it('GET /api/exchange-rates/resolve dengan cabang B -> 403 bagi user view_all_branches perusahaan A', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        cssUsdRate('16000', '2026-03-01');
        ExchangeRate::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '17777',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'effective_from' => '2026-03-01',
            'effective_to' => null,
            'is_active' => true,
        ]);

        Sanctum::actingAs(cssUser($companyA, cssPermissions('exchange_rate')));

        $query = '?from_currency=USD&rate_type=commercial_psak10&date=2026-03-15&branch_id=';

        getJson('/api/exchange-rates/resolve' . $query . $branchB->id)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        // Respons seragam walau parameter lain tidak valid (tanpa oracle validasi).
        getJson('/api/exchange-rates/resolve?from_currency=XX&rate_type=bogus&date=bad&branch_id=' . $branchB->id)
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $own = getJson('/api/exchange-rates/resolve' . $query . $branchA->id)->assertOk();
        expect((string) $own->json('data.rate'))->not->toContain('17777');
    });
});

describe('Landed cost: payload lintas perusahaan ditolak', function () {
    it('POST/PUT menolak goods_receipt_id dan supplier_bill_id milik perusahaan B', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $fiscalYear = FiscalYear::factory()->create([
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
        $credit = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => '21100',
            'type' => 'liability',
            'normal_balance' => 'credit',
            'is_active' => true,
        ]);

        $makeReceipt = function (Company $company, Branch $branch): GoodsReceipt {
            $warehouse = cssWarehouse($branch);
            $receipt = GoodsReceipt::factory()->create([
                'warehouse_id' => $warehouse->id,
                'company_id' => $company->id,
                'status' => 'confirmed',
                'receipt_date' => '2026-01-10',
                'confirmed_at' => now(),
            ]);
            GoodsReceiptItem::factory()->create([
                'goods_receipt_id' => $receipt->id,
                'quantity_accepted' => '10',
                'unit_price' => '1000',
            ]);

            return $receipt;
        };

        $receiptA = $makeReceipt($companyA, $branchA);
        $receiptB = $makeReceipt($companyB, $branchB);
        $billA = SupplierBill::factory()->create(['branch_id' => $branchA->id, 'company_id' => $companyA->id]);
        $billB = SupplierBill::factory()->create(['branch_id' => $branchB->id, 'company_id' => $companyB->id]);

        $payload = fn (GoodsReceipt $receipt, ?SupplierBill $bill = null): array => [
            'branch_id' => $branchA->id,
            'goods_receipt_id' => $receipt->id,
            'cost_date' => '2026-01-15',
            'allocation_method' => LandedCost::METHOD_VALUE,
            'currency' => 'IDR',
            'lines' => [[
                'cost_type' => 'freight',
                'description' => 'Biaya angkut pembelian',
                'credit_account_id' => $credit->id,
                'amount' => '1000.00',
                ...($bill !== null ? ['supplier_bill_id' => $bill->id] : []),
            ]],
        ];

        Sanctum::actingAs(cssUser($companyA, [...cssPermissions('landed_cost'), 'landed_cost.post']));

        postJson('/api/landed-costs', $payload($receiptB))
            ->assertStatus(422)->assertJsonValidationErrors(['goods_receipt_id']);
        postJson('/api/landed-costs', $payload($receiptA, $billB))
            ->assertStatus(422)->assertJsonValidationErrors(['lines.0.supplier_bill_id']);
        expect(LandedCost::query()->count())->toBe(0);

        // Kontrol positif: GR dan tagihan perusahaan A diterima.
        $created = postJson('/api/landed-costs', $payload($receiptA, $billA))->assertCreated();
        $key = $created->json('data.ulid') ?? $created->json('data.id');

        putJson("/api/landed-costs/{$key}", ['lines' => $payload($receiptA, $billB)['lines']])
            ->assertStatus(422)->assertJsonValidationErrors(['lines.0.supplier_bill_id']);
        putJson("/api/landed-costs/{$key}", ['lines' => $payload($receiptA, $billA)['lines']])->assertOk();
    });
});

describe('Sales order: payload lintas perusahaan ditolak', function () {
    it('POST/PUT menolak customer, penawaran, gudang default, dan gudang baris milik perusahaan B', function () {
        [$companyA, $companyB] = cssCompanies();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $customerA = Customer::factory()->create(['branch_id' => $branchA->id, 'company_id' => $companyA->id]);
        $customerB = Customer::factory()->create(['branch_id' => $branchB->id, 'company_id' => $companyB->id]);
        $quotationB = SalesQuotation::factory()->create([
            'branch_id' => $branchB->id,
            'company_id' => $companyB->id,
            'customer_id' => $customerB->id,
        ]);
        $warehouseA = cssWarehouse($branchA);
        $warehouseB = cssWarehouse($branchB);
        $productB = Product::factory()->create(['company_id' => $companyB->id]);

        $payload = fn (array $overrides = [], array $itemOverrides = []): array => array_replace([
            'customer_id' => $customerA->id,
            'branch_id' => $branchA->id,
            'order_date' => '2026-03-01',
            'items' => [[
                'item_type' => 'non_stock',
                'description' => 'Jasa instalasi',
                'quantity' => '1',
                'unit_price' => '1000.00',
                ...$itemOverrides,
            ]],
        ], $overrides);

        Sanctum::actingAs(cssUser($companyA, cssPermissions('sales_order')));

        $cases = [
            'customer_id' => $payload(['customer_id' => $customerB->id]),
            'sales_quotation_id' => $payload(['sales_quotation_id' => $quotationB->id]),
            'default_warehouse_id' => $payload(['default_warehouse_id' => $warehouseB->id]),
            'items.*.warehouse_id' => $payload([], ['warehouse_id' => $warehouseB->id]),
        ];

        foreach ($cases as $label => $body) {
            postJson('/api/sales-orders', $body)
                ->assertForbidden("POST {$label} lintas perusahaan lolos")
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        // Parser differential: bentuk koersif ("+id", 2.0, true) tidak boleh lolos sebagai id perusahaan B.
        $coerced = fn (int $id): array => ['signed' => "+{$id}", 'float' => (float) $id];
        $coercedCases = [];
        foreach ($coerced($customerB->id) as $form => $value) {
            $coercedCases["customer_id {$form}"] = $payload(['customer_id' => $value]);
        }
        foreach ($coerced($quotationB->id) as $form => $value) {
            $coercedCases["sales_quotation_id {$form}"] = $payload(['sales_quotation_id' => $value]);
        }
        foreach ($coerced($warehouseB->id) as $form => $value) {
            $coercedCases["default_warehouse_id {$form}"] = $payload(['default_warehouse_id' => $value]);
            $coercedCases["items.*.warehouse_id {$form}"] = $payload([], ['warehouse_id' => $value]);
        }
        foreach ($coerced($productB->id) as $form => $value) {
            $coercedCases["items.*.product_id {$form}"] = $payload([], ['product_id' => $value]);
        }
        $coercedCases['items.*.product_id plain'] = $payload([], ['product_id' => $productB->id]);

        foreach ($coercedCases as $label => $body) {
            postJson('/api/sales-orders', $body, [], JSON_PRESERVE_ZERO_FRACTION)
                ->assertForbidden("POST {$label} lolos")
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        // Boolean `true` (dipaksa DB menjadi id 1) tidak boleh lolos: 403 bila id 1 milik perusahaan B,
        // selain itu 422 dari validasi (sebelum `exists`). Tidak pernah 2xx/500, tergantung auto-increment.
        $booleanCases = [
            'customer_id' => $payload(['customer_id' => true]),
            'default_warehouse_id' => $payload(['default_warehouse_id' => true]),
            'sales_quotation_id' => $payload(['sales_quotation_id' => true]),
            'items.*.product_id' => $payload([], ['product_id' => true]),
            'items.*.warehouse_id' => $payload([], ['warehouse_id' => true]),
        ];

        foreach ($booleanCases as $label => $body) {
            $status = postJson('/api/sales-orders', $body)->status();
            expect($status)->toBeIn([403, 422], "POST {$label}=true menghasilkan {$status}");
        }
        expect(SalesOrder::query()->where('customer_id', $customerB->id)->count())->toBe(0);

        // Kontrol positif: semua rujukan milik perusahaan A.
        $created = postJson('/api/sales-orders', $payload(['default_warehouse_id' => $warehouseA->id]))->assertCreated();
        $key = $created->json('data.ulid') ?? $created->json('data.id');

        $updates = [
            'customer_id' => ['customer_id' => $customerB->id],
            'sales_quotation_id' => ['sales_quotation_id' => $quotationB->id],
            'default_warehouse_id' => ['default_warehouse_id' => $warehouseB->id],
            'items.*.warehouse_id' => $payload([], ['warehouse_id' => $warehouseB->id]),
        ];

        $updates['customer_id signed'] = ['customer_id' => "+{$customerB->id}"];
        $updates['customer_id float'] = ['customer_id' => (float) $customerB->id];
        $updates['sales_quotation_id signed'] = ['sales_quotation_id' => "+{$quotationB->id}"];
        $updates['default_warehouse_id float'] = ['default_warehouse_id' => (float) $warehouseB->id];
        $updates['items.*.warehouse_id signed'] = $payload([], ['warehouse_id' => "+{$warehouseB->id}"]);
        $updates['items.*.product_id float'] = $payload([], ['product_id' => (float) $productB->id]);
        $updates['items.*.product_id plain'] = $payload([], ['product_id' => $productB->id]);

        foreach ($updates as $label => $body) {
            putJson("/api/sales-orders/{$key}", $body, [], JSON_PRESERVE_ZERO_FRACTION)
                ->assertForbidden("PUT {$label} lintas perusahaan lolos")
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        // Kontrol same-company: operator koersif yang sama tidak boleh diterima validasi (422).
        // Membuktikan 403 di atas berasal dari scope perusahaan, bukan dari tipe data saja.
        $quotationA = SalesQuotation::factory()->create([
            'branch_id' => $branchA->id,
            'company_id' => $companyA->id,
            'customer_id' => $customerA->id,
        ]);
        $productA = Product::factory()->create(['company_id' => $companyA->id]);

        $strictIntegerFields = [
            'customer_id' => $customerA->id,
            'branch_id' => $branchA->id,
            'company_id' => $companyA->id,
            'sales_quotation_id' => $quotationA->id,
            'default_warehouse_id' => $warehouseA->id,
            'items.*.warehouse_id' => $warehouseA->id,
            'items.*.product_id' => $productA->id,
        ];

        $coercionModels = [
            'customer_id' => Customer::class,
            'sales_quotation_id' => SalesQuotation::class,
            'default_warehouse_id' => Warehouse::class,
            'items.*.warehouse_id' => Warehouse::class,
            'items.*.product_id' => Product::class,
        ];

        $sameCompanyForms = [
            'signed' => fn (int $id) => "+{$id}",
            'float' => fn (int $id) => (float) $id,
            'true' => fn (int $id) => true,
        ];

        $postBody = function (string $field, mixed $value) use ($payload): array {
            if (str_starts_with($field, 'items.*.')) {
                return $payload([], [substr($field, strlen('items.*.')) => $value]);
            }

            return $payload([$field => $value]);
        };
        $putBody = function (string $field, mixed $value): array {
            if (str_starts_with($field, 'items.*.')) {
                return ['items' => [[
                    'item_type' => 'non_stock',
                    'description' => 'Jasa instalasi',
                    'quantity' => '1',
                    'unit_price' => '1000.00',
                    substr($field, strlen('items.*.')) => $value,
                ]]];
            }

            return [$field => $value];
        };

        $orderKeyColumn = preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', (string) $key) === 1 ? 'ulid' : 'id';
        $before = SalesOrder::query()->where($orderKeyColumn, $key)->firstOrFail()->toArray();

        foreach ($strictIntegerFields as $field => $id) {
            foreach ($sameCompanyForms as $form => $encode) {
                $value = $encode($id);
                $label = "{$field} {$form}";

                // `true` dipaksa DB menjadi id 1: bila baris #1 milik perusahaan lain, guard cakupan (yang berjalan
                // sebelum validasi) menjawab 403; selain itu validasi ketat menjawab 422. Bentuk lain selalu 422.
                $foreignRow = $form === 'true' && isset($coercionModels[$field])
                    && ($row = $coercionModels[$field]::query()->find(1)) !== null
                    && (int) ($row->company_id ?? $companyA->id) !== $companyA->id;

                foreach ([
                    'POST' => postJson('/api/sales-orders', $postBody($field, $value), [], JSON_PRESERVE_ZERO_FRACTION),
                    'PUT' => putJson("/api/sales-orders/{$key}", $putBody($field, $value), [], JSON_PRESERVE_ZERO_FRACTION),
                ] as $method => $response) {
                    if ($foreignRow) {
                        $response->assertForbidden("{$method} {$label} baris #1 lintas perusahaan lolos")
                            ->assertJsonPath('error_code', 'company.scope_forbidden');

                        continue;
                    }

                    $response->assertUnprocessable("{$method} {$label} same-company lolos")
                        ->assertJsonValidationErrors([str_replace('items.*.', 'items.0.', $field)]);
                }
            }
        }

        $after = SalesOrder::query()->where($orderKeyColumn, $key)->firstOrFail()->toArray();
        expect($after)->toBe($before)
            ->and(SalesOrder::query()->where($orderKeyColumn, $key)->count())->toBe(1);

        foreach (['customer_id', 'default_warehouse_id', 'sales_quotation_id'] as $field) {
            $status = putJson("/api/sales-orders/{$key}", [$field => true])->status();
            expect($status)->toBeIn([403, 422], "PUT {$field}=true menghasilkan {$status}");
        }
        putJson("/api/sales-orders/{$key}", ['default_warehouse_id' => $warehouseA->id])->assertOk();
    });
});
