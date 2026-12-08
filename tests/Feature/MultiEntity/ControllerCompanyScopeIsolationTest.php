<?php

use App\Models\Account;
use App\Models\Asset;
use App\Models\BomHeader;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Project;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Perusahaan default (yang dipakai fallback resolver) dan perusahaan kedua.
 *
 * @return array{0: Company, 1: Company}
 */
function ccsCompanies(): array
{
    $a = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();

    return [$a, Company::factory()->create()];
}

function ccsBranch(Company $company): Branch
{
    return Branch::factory()->create(['company_id' => $company->id]);
}

/**
 * Pengguna ber-employment di $company dengan izin tertentu (tanpa view_all_branches/companies kecuali diminta).
 *
 * @param  array<int, string>  $permissions
 */
function ccsUser(Company $company, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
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
 * Jurnal posted satu pendapatan + satu beban milik $company.
 */
function ccsPostJournal(Company $company, FiscalYear $fiscalYear, CoaVersion $coa, string $revenue, string $expense): void
{
    $revenueAccount = Account::query()->firstOrCreate(
        ['coa_version_id' => $coa->id, 'code' => '41000'],
        ['name' => 'Pendapatan', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 1, 'is_active' => true],
    );
    $expenseAccount = Account::query()->firstOrCreate(
        ['coa_version_id' => $coa->id, 'code' => '51000'],
        ['name' => 'Beban', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 1, 'is_active' => true],
    );

    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => '2026-03-10',
        'status' => 'posted',
        'journal_type' => 'general',
        'branch_id' => null,
    ]);
    $entry->lines()->create(['account_id' => $revenueAccount->id, 'debit' => '0.00', 'credit' => $revenue]);
    $entry->lines()->create(['account_id' => $expenseAccount->id, 'debit' => $expense, 'credit' => '0.00']);
}

/**
 * @return array<int, int|string>
 */
function ccsIds(string $url, array $headers = []): array
{
    return collect(getJson($url, $headers)->assertOk()->json('data'))->pluck('id')->all();
}

describe('Master & transaksi: daftar dan aksi per record terisolasi per perusahaan', function () {
    it('AR/AP/Inventory/Assets: index hanya memuat perusahaan aktif; show/update/destroy lintas perusahaan 403 tanpa mutasi', function (string $permission, string $path, string $modelClass) {
        [$companyA, $companyB] = ccsCompanies();
        $branchA = ccsBranch($companyA);
        $branchB = ccsBranch($companyB);

        $recordA = $modelClass::factory()->create(['branch_id' => $branchA->id]);
        $recordB = $modelClass::factory()->create(['branch_id' => $branchB->id]);
        expect((int) $recordA->company_id)->toBe($companyA->id)
            ->and((int) $recordB->company_id)->toBe($companyB->id);

        Sanctum::actingAs(ccsUser($companyA, [$permission, "{$permission}.edit", "{$permission}.delete", 'view_all_branches']));

        $ids = ccsIds("/api/{$path}?per_page=100");
        expect($ids)->toContain($recordA->id)->not->toContain($recordB->id);

        getJson("/api/{$path}/{$recordA->getRouteKey()}")->assertOk();
        getJson("/api/{$path}/{$recordB->getRouteKey()}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/{$path}/{$recordB->getRouteKey()}", ['name' => 'Diubah Lintas Perusahaan'])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        $this->deleteJson("/api/{$path}/{$recordB->getRouteKey()}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect($modelClass::query()->whereKey($recordB->id)->exists())->toBeTrue()
            ->and($recordB->fresh()->name)->toBe($recordB->name);

        // Beralih perusahaan (view_all_companies + X-Company-Id): B melihat hanya miliknya.
        Sanctum::actingAs(ccsUser($companyA, [$permission, 'view_all_branches', 'view_all_companies']));
        $idsB = ccsIds("/api/{$path}?per_page=100", ['X-Company-Id' => (string) $companyB->id]);
        expect($idsB)->toContain($recordB->id)->not->toContain($recordA->id);
    })->with([
        'customers (AR)' => ['customer', 'customers', Customer::class],
        'suppliers (AP)' => ['supplier', 'suppliers', Supplier::class],
        'products (Inventory)' => ['product', 'products', Product::class],
        'warehouses (Inventory)' => ['warehouse', 'warehouses', Warehouse::class],
        'assets' => ['asset', 'assets', Asset::class],
    ]);

    it('payload tulis yang merujuk cabang perusahaan lain ditolak 403 sebelum validasi (anti-oracle)', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);

        Sanctum::actingAs(ccsUser($companyA, ['warehouse', 'warehouse.create', 'view_all_branches']));

        postJson('/api/warehouses', ['name' => 'Gudang Lintas', 'code' => 'GDG-X', 'branch_id' => $branchB->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        expect(Warehouse::query()->where('code', 'GDG-X')->exists())->toBeFalse();
    });
});

describe('Laporan keuangan: FinancialReportService per perusahaan', function () {
    beforeEach(function () {
        $this->fiscalYear = FiscalYear::factory()->create([
            'name' => 'FY-2026-ccs',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $this->coa = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    });

    it('trial balance, income statement, dan balance sheet hanya menghitung jurnal perusahaan aktif', function () {
        [$companyA, $companyB] = ccsCompanies();
        ccsPostJournal($companyA, $this->fiscalYear, $this->coa, '1000.00', '400.00');
        ccsPostJournal($companyB, $this->fiscalYear, $this->coa, '5000.00', '1000.00');

        Sanctum::actingAs(ccsUser($companyA, ['trial_balance_report', 'income_statement_report', 'balance_sheet_report', 'view_all_branches']));
        $query = "?fiscal_year_id={$this->fiscalYear->id}";

        $tb = collect(getJson("/api/reports/trial-balance{$query}")->assertOk()->json('report'));
        expect((float) $tb->firstWhere('code', '41000')['credit'])->toBe(1000.0)
            ->and((float) $tb->firstWhere('code', '51000')['debit'])->toBe(400.0);

        $is = getJson("/api/reports/income-statement{$query}")->assertOk()->json('report.totals');
        expect((float) $is['revenue'])->toBe(1000.0)
            ->and((float) $is['expense'])->toBe(400.0)
            ->and((float) $is['net_income'])->toBe(600.0);

        $bs = getJson("/api/reports/balance-sheet{$query}")->assertOk()->json('report.totals');
        expect((float) $bs['current_year_earnings'])->toBe(600.0);

        // Perusahaan B (hak view_all_companies): angka hanya milik B.
        Sanctum::actingAs(ccsUser($companyA, ['trial_balance_report', 'income_statement_report', 'balance_sheet_report', 'view_all_branches', 'view_all_companies']));
        $headers = ['X-Company-Id' => (string) $companyB->id];

        $isB = getJson("/api/reports/income-statement{$query}", $headers)->assertOk()->json('report.totals');
        expect((float) $isB['revenue'])->toBe(5000.0)
            ->and((float) $isB['net_income'])->toBe(4000.0);
        $bsB = getJson("/api/reports/balance-sheet{$query}", $headers)->assertOk()->json('report.totals');
        expect((float) $bsB['current_year_earnings'])->toBe(4000.0);
        $tbB = collect(getJson("/api/reports/trial-balance{$query}", $headers)->assertOk()->json('report'));
        expect((float) $tbB->firstWhere('code', '41000')['credit'])->toBe(5000.0);
    });

    it('user tanpa view_all_companies tidak bisa membaca laporan perusahaan lain (403)', function () {
        [$companyA, $companyB] = ccsCompanies();
        ccsPostJournal($companyB, $this->fiscalYear, $this->coa, '5000.00', '1000.00');

        Sanctum::actingAs(ccsUser($companyA, ['income_statement_report', 'trial_balance_report', 'financial_dashboard']));

        foreach (['reports/income-statement', 'reports/trial-balance', 'financial-dashboard'] as $path) {
            getJson("/api/{$path}?fiscal_year_id={$this->fiscalYear->id}", ['X-Company-Id' => (string) $companyB->id])
                ->assertForbidden()
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }
    });

    it('single-company: tanpa X-Company-Id seluruh jurnal perusahaan default tampil (zero regression)', function () {
        [$default] = ccsCompanies();
        ccsPostJournal($default, $this->fiscalYear, $this->coa, '700.00', '200.00');

        Sanctum::actingAs(ccsUser($default, ['income_statement_report']));

        $is = getJson("/api/reports/income-statement?fiscal_year_id={$this->fiscalYear->id}")->assertOk()->json('report.totals');
        expect((float) $is['revenue'])->toBe(700.0)->and((float) $is['net_income'])->toBe(500.0);
    });

    it('jurnal legacy tanpa company_id dihitung sebagai milik perusahaan default saja', function () {
        [$default, $other] = ccsCompanies();
        ccsPostJournal($default, $this->fiscalYear, $this->coa, '300.00', '100.00');
        JournalEntry::query()->update(['company_id' => null]);

        Sanctum::actingAs(ccsUser($default, ['income_statement_report', 'view_all_companies']));
        $query = "?fiscal_year_id={$this->fiscalYear->id}";

        expect((float) getJson("/api/reports/income-statement{$query}")->assertOk()->json('report.totals.revenue'))->toBe(300.0)
            ->and((float) getJson("/api/reports/income-statement{$query}", ['X-Company-Id' => (string) $other->id])
                ->assertOk()->json('report.totals.revenue'))->toBe(0.0);
    });
});

describe('Period closing export & reorder point', function () {
    it('POST /api/period-closings/export hanya memuat perusahaan aktif', function () {
        Excel::fake();
        [$companyA, $companyB] = ccsCompanies();
        [$fiscalYear] = [FiscalYear::factory()->create(['status' => 'open'])];
        $closingA = PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id, 'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 1, 'period_year' => 2026, 'closing_type' => 'monthly',
        ]);
        $closingB = PeriodClosing::factory()->closed()->create([
            'company_id' => $companyB->id, 'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 2, 'period_year' => 2026, 'closing_type' => 'monthly',
        ]);

        Sanctum::actingAs(ccsUser($companyA, ['period_closing']));

        $response = postJson('/api/period-closings/export', [])->assertOk()->assertJsonStructure(['url', 'filename']);

        Excel::assertStored('exports/' . $response->json('filename'), 'public', function ($export) use ($closingA, $closingB): bool {
            $ids = $export->query()->pluck('id')->all();

            return in_array($closingA->id, $ids, true) && ! in_array($closingB->id, $ids, true);
        });
    });

    it('WarehouseReorderPoint: gudang perusahaan lain 403 saat store dan record lintas perusahaan 403', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchA = ccsBranch($companyA);
        $branchB = ccsBranch($companyB);
        $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id]);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);
        $productA = Product::factory()->create(['branch_id' => $branchA->id]);
        $productB = Product::factory()->create(['branch_id' => $branchB->id]);

        $pointA = WarehouseReorderPoint::factory()->create(['company_id' => $companyA->id, 'branch_id' => $branchA->id, 'warehouse_id' => $warehouseA->id, 'product_id' => $productA->id]);
        $pointB = WarehouseReorderPoint::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id, 'warehouse_id' => $warehouseB->id, 'product_id' => $productB->id]);

        Sanctum::actingAs(ccsUser($companyA, ['warehouse_reorder_point', 'warehouse_reorder_point.create', 'warehouse_reorder_point.edit', 'purchase_request.create', 'view_all_branches']));

        $ids = ccsIds('/api/warehouse-reorder-points?per_page=100');
        expect($ids)->toContain($pointA->id)->not->toContain($pointB->id);

        // low-stock tidak membocorkan titik perusahaan lain; generate PR atas titik B -> 404 seragam.
        $lowIds = collect(getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))->pluck('reorder_point_id')->all();
        expect($lowIds)->not->toContain($pointB->id);
        postJson('/api/warehouse-reorder-points/generate-purchase-request', ['items' => [['reorder_point_ulid' => $pointB->ulid]]])
            ->assertNotFound();

        getJson("/api/warehouse-reorder-points/{$pointB->getRouteKey()}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/warehouse-reorder-points', [
            'warehouse_id' => $warehouseB->id,
            'product_id' => $productB->id,
            'min_qty' => 5,
            'reorder_qty' => 10,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

describe('Phase 4A/4B/4C: Subscriptions, Manufacturing, Projects terisolasi per perusahaan', function () {
    it('Subscriptions: plan perusahaan lain tidak tampil dan show 403', function () {
        [$companyA, $companyB] = ccsCompanies();
        $planA = SubscriptionPlan::factory()->create(['company_id' => $companyA->id]);
        $planB = SubscriptionPlan::factory()->create(['company_id' => $companyB->id]);

        Sanctum::actingAs(ccsUser($companyA, ['subscription_plan', 'subscription_plan.edit']));

        $ids = ccsIds('/api/subscription-plans?per_page=100');
        expect($ids)->toContain($planA->id)->not->toContain($planB->id);
        getJson("/api/subscription-plans/{$planB->id}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        $this->deleteJson("/api/subscription-plans/{$planB->id}")->assertForbidden();
        expect(SubscriptionPlan::query()->whereKey($planB->id)->exists())->toBeTrue();
    });

    it('Manufacturing: BOM perusahaan lain tidak tampil dan show 403', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchA = ccsBranch($companyA);
        $branchB = ccsBranch($companyB);
        $bomA = BomHeader::factory()->create(['company_id' => $companyA->id, 'branch_id' => $branchA->id, 'finished_product_id' => Product::factory()->finishedGood()->create()->id]);
        $bomB = BomHeader::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id, 'finished_product_id' => Product::factory()->finishedGood()->create()->id]);

        Sanctum::actingAs(ccsUser($companyA, ['bom', 'view_all_branches']));

        $ids = ccsIds('/api/boms?per_page=100');
        expect($ids)->toContain($bomA->id)->not->toContain($bomB->id);
        getJson("/api/boms/{$bomB->id}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('Projects: proyek perusahaan lain tidak tampil, show 403, dan profitabilitas terisolasi', function () {
        [$companyA, $companyB] = ccsCompanies();
        $projectA = Project::factory()->create(['branch_id' => ccsBranch($companyA)->id]);
        $projectB = Project::factory()->create(['branch_id' => ccsBranch($companyB)->id]);
        expect((int) $projectA->company_id)->toBe($companyA->id)->and((int) $projectB->company_id)->toBe($companyB->id);

        Sanctum::actingAs(ccsUser($companyA, ['project', 'project_profitability_report', 'view_all_branches']));

        $ids = ccsIds('/api/projects?per_page=100');
        expect($ids)->toContain($projectA->id)->not->toContain($projectB->id);
        getJson("/api/projects/{$projectB->id}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        // Kontrak #1105: profitabilitas proyek perusahaan lain = 404 (tanpa oracle keberadaan), bukan 403.
        getJson("/api/projects/{$projectB->ulid}/profitability")->assertNotFound();

        $profitIds = collect(getJson('/api/reports/project-profitability')->assertOk()->json('data'))->pluck('id')->all();
        expect($profitIds)->not->toContain($projectB->id);
    });
});
