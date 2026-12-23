<?php

use App\Actions\Subscriptions\RecognizeDeferredSubscriptionRevenueAction;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\RecurringJournal;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionRevenueSchedule;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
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

describe('Review PR #1137: sub-resource proyek (ProjectTask/Member/Milestone) terisolasi per perusahaan', function () {
    it('user view_all_branches perusahaan A mendapat 404 seragam pada task/member/milestone proyek perusahaan B', function () {
        [$companyA, $companyB] = ccsCompanies();
        $projectA = Project::factory()->create(['branch_id' => ccsBranch($companyA)->id]);
        $projectB = Project::factory()->create(['branch_id' => ccsBranch($companyB)->id]);
        $taskB = ProjectTask::factory()->create(['project_id' => $projectB->id]);
        $memberB = ProjectMember::factory()->create(['project_id' => $projectB->id]);
        $milestoneB = ProjectMilestone::factory()->create(['project_id' => $projectB->id]);
        $taskA = ProjectTask::factory()->create(['project_id' => $projectA->id]);

        Sanctum::actingAs(ccsUser($companyA, ['project', 'project.create', 'project.edit', 'project.delete', 'view_all_branches']));

        getJson("/api/projects/{$projectA->ulid}/tasks")->assertOk();
        getJson("/api/projects/{$projectA->ulid}/tasks/{$taskA->ulid}")->assertOk();

        foreach (['tasks' => $taskB, 'members' => $memberB, 'milestones' => $milestoneB] as $segment => $child) {
            getJson("/api/projects/{$projectB->ulid}/{$segment}")->assertNotFound();
            getJson("/api/projects/{$projectB->ulid}/{$segment}/{$child->ulid}")->assertNotFound();
            postJson("/api/projects/{$projectB->ulid}/{$segment}", ['name' => 'Lintas Perusahaan'])->assertNotFound();
            putJson("/api/projects/{$projectB->ulid}/{$segment}/{$child->ulid}", ['name' => 'Diubah'])->assertNotFound();
            deleteJson("/api/projects/{$projectB->ulid}/{$segment}/{$child->ulid}")->assertNotFound();
        }

        expect(ProjectTask::query()->whereKey($taskB->id)->exists())->toBeTrue()
            ->and(ProjectMember::query()->whereKey($memberB->id)->exists())->toBeTrue()
            ->and(ProjectMilestone::query()->whereKey($milestoneB->id)->exists())->toBeTrue();
    });

    it('ProjectTimesheetController::store menolak karyawan berpenempatan di perusahaan lain (404)', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $employeeB = Employee::factory()->create();
        Employment::factory()->create(['employee_id' => $employeeB->id, 'branch_id' => $branchB->id, 'is_current' => true]);
        expect((int) Employment::query()->where('employee_id', $employeeB->id)->value('company_id'))->toBe($companyB->id);

        Sanctum::actingAs(ccsUser($companyA, ['project_timesheet', 'project_timesheet.create', 'view_all_branches']));

        postJson('/api/project-timesheets', ['employee_id' => $employeeB->id, 'week_start_date' => '2026-03-02', 'entries' => []])
            ->assertNotFound();
        $this->assertDatabaseMissing('project_timesheets', ['employee_id' => $employeeB->id]);
    });
});

describe('Review PR #1137: Manufacturing (BOM summary/explode, SaveBomAction, ProductionOrder)', function () {
    /**
     * BOM aktif satu komponen: header milik $company, tanpa cabang (BOM bersama).
     */
    function ccsActiveBom(Company $company, Product $finished, Product $raw): BomHeader
    {
        $header = BomHeader::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'finished_product_id' => $finished->id]);
        $version = BomVersion::factory()->active()->create(['bom_header_id' => $header->id]);
        BillOfMaterial::factory()->create([
            'bom_version_id' => $version->id, 'finished_product_id' => $finished->id, 'raw_material_id' => $raw->id,
            'quantity' => '1.0000', 'waste_percentage' => '0.00',
        ]);

        return $header;
    }

    it('summary daftar BOM tidak menghitung BOM bersama (tanpa cabang) milik perusahaan lain', function () {
        [$companyA, $companyB] = ccsCompanies();
        ccsActiveBom($companyA, Product::factory()->finishedGood()->create(), Product::factory()->rawMaterial()->create());
        ccsActiveBom($companyB, Product::factory()->finishedGood()->create(), Product::factory()->rawMaterial()->create());
        ccsActiveBom($companyB, Product::factory()->finishedGood()->create(), Product::factory()->rawMaterial()->create());

        Sanctum::actingAs(ccsUser($companyA, ['bom', 'view_all_branches']));
        expect(getJson('/api/boms')->assertOk()->json('summary'))->toMatchArray(['total_boms' => 1, 'active_versions' => 1]);

        // Pengguna ber-cabang (orWhereNull branch_id) juga tidak boleh melihat hitungan perusahaan B.
        $branchA = ccsBranch($companyA);
        $scoped = ccsUser($companyA, ['bom']);
        Employment::query()->where('employee_id', $scoped->employee->id)->update(['branch_id' => $branchA->id]);
        Sanctum::actingAs($scoped);
        expect(getJson('/api/boms')->assertOk()->json('summary.total_boms'))->toBe(1);
    });

    it('explode: gudang perusahaan lain 403 dan biaya stok perusahaan lain tidak bocor', function () {
        [$companyA, $companyB] = ccsCompanies();
        $raw = Product::factory()->rawMaterial()->create(['cost' => '100.00']);
        $bomA = ccsActiveBom($companyA, Product::factory()->finishedGood()->create(), $raw);
        $warehouseB = Warehouse::factory()->create(['branch_id' => ccsBranch($companyB)->id]);
        StockMovement::factory()->create([
            'product_id' => $raw->id, 'warehouse_id' => $warehouseB->id, 'movement_type' => 'goods_receipt',
            'average_cost_after' => '9999.00', 'moved_at' => now(), 'company_id' => $companyB->id,
        ]);

        Sanctum::actingAs(ccsUser($companyA, ['bom', 'view_all_branches']));

        getJson("/api/boms/{$bomA->ulid}/explode?quantity=1&warehouse_id={$warehouseB->id}")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $data = getJson("/api/boms/{$bomA->ulid}/explode?quantity=1")->assertOk()->json('data');
        expect((string) $data['total_material_cost'])->toBe('100.00');
    });

    it('SaveBomAction: mengosongkan branch_id BOM perusahaan B mempertahankan company_id (tidak pindah ke perusahaan pertama)', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $header = BomHeader::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id, 'finished_product_id' => Product::factory()->finishedGood()->create()->id]);
        BomVersion::factory()->create(['bom_header_id' => $header->id]);

        Sanctum::actingAs(ccsUser($companyB, ['bom', 'bom.edit', 'view_all_branches']));

        putJson("/api/boms/{$header->ulid}", ['branch_id' => null])->assertOk();

        expect($header->fresh()->branch_id)->toBeNull()
            ->and((int) $header->fresh()->company_id)->toBe($companyB->id)
            ->and(BomHeader::resolveCompanyId(null))->toBe($companyA->id);
    });

    it('ProductionOrderController: order perusahaan asing tetap 404 seragam (bukan 403)', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $order = ProductionOrder::factory()->create(['company_id' => $companyB->id, 'branch_id' => $branchB->id]);

        Sanctum::actingAs(ccsUser($companyA, ['production_order', 'production_order.edit', 'production_order.delete', 'view_all_branches']));

        getJson("/api/production-orders/{$order->ulid}")->assertNotFound();
        putJson("/api/production-orders/{$order->ulid}", ['quantity' => 'bukan-angka'])->assertNotFound();
        deleteJson("/api/production-orders/{$order->ulid}")->assertNotFound();
    });
});

describe('Review PR #1137: Subscriptions (pengakuan pendapatan, ganti paket, billing run)', function () {
    /**
     * Jadwal pengakuan pending milik $company tanpa cabang, lengkap dengan faktur terposting, COA, dan akun 21310/41200.
     */
    function ccsRevenueSchedule(Company $company): SubscriptionRevenueSchedule
    {
        $fiscalYear = FiscalYear::query()->where('name', 'FY-2026-rev')->first()
            ?? FiscalYear::factory()->create(['name' => 'FY-2026-rev', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
        $coa = CoaVersion::query()->where('fiscal_year_id', $fiscalYear->id)->first()
            ?? CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

        foreach ([['21310', 'liability', 'credit', 'subscription_deferred_revenue_account_id'], ['41200', 'revenue', 'credit', 'subscription_revenue_account_id']] as [$code, $type, $normal, $setting]) {
            $account = Account::query()->firstOrCreate(
                ['coa_version_id' => $coa->id, 'code' => $code],
                ['name' => "Akun {$code}", 'type' => $type, 'normal_balance' => $normal, 'level' => 1, 'is_active' => true],
            );
            Setting::query()->updateOrCreate(['key' => $setting], ['group' => 'accounting', 'value' => (string) $account->id, 'type' => 'string']);
        }

        $plan = SubscriptionPlan::factory()->create(['company_id' => $company->id]);
        $subscription = CustomerSubscription::factory()->create(['company_id' => $company->id, 'branch_id' => null, 'subscription_plan_id' => $plan->id]);
        $invoice = CustomerInvoice::factory()->create([
            'status' => 'sent', 'fiscal_year_id' => $fiscalYear->id, 'branch_id' => ccsBranch($company)->id,
            'journal_entry_id' => JournalEntry::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'posted'])->id,
        ]);
        $record = SubscriptionBillingRecord::factory()->create([
            'customer_subscription_id' => $subscription->id, 'company_id' => $company->id, 'branch_id' => null,
            'customer_invoice_id' => $invoice->id, 'status' => 'pending', 'paid_at' => null,
        ]);

        return SubscriptionRevenueSchedule::factory()->create([
            'company_id' => $company->id, 'branch_id' => null, 'subscription_billing_record_id' => $record->id,
            'customer_subscription_id' => $subscription->id, 'recognition_month' => '2026-03-01', 'amount' => '500000.00',
        ]);
    }

    it('RecognizeDeferredSubscriptionRevenueAction: jurnal diposting ke perusahaan jadwal dan kunci periode dievaluasi di perusahaan itu', function () {
        [$companyA, $companyB] = ccsCompanies();
        $schedule = ccsRevenueSchedule($companyB);
        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id, 'fiscal_year_id' => $schedule->billingRecord->customerInvoice->fiscal_year_id,
            'closing_type' => 'monthly', 'period_year' => 2026, 'period_month' => 3,
        ]);

        // Kunci periode perusahaan A TIDAK boleh memblokir jadwal perusahaan B (CLI/queue tanpa konteks request).
        $result = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2026-03-31');

        expect($result['recognized'])->toBe(1)->and($result['failed'])->toBe([]);
        $journal = JournalEntry::query()->findOrFail($schedule->fresh()->journal_entry_id);
        expect((int) $journal->company_id)->toBe($companyB->id);
    });

    it('RecognizeDeferredSubscriptionRevenueAction: kunci periode perusahaan jadwal sendiri tetap menolak', function () {
        [, $companyB] = ccsCompanies();
        $schedule = ccsRevenueSchedule($companyB);
        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyB->id, 'fiscal_year_id' => $schedule->billingRecord->customerInvoice->fiscal_year_id,
            'closing_type' => 'monthly', 'period_year' => 2026, 'period_month' => 3,
        ]);

        $result = app(RecognizeDeferredSubscriptionRevenueAction::class)->execute('2026-03-31');

        expect($result['recognized'])->toBe(0)->and($result['failed'])->toHaveCount(1)
            ->and($schedule->fresh()->status)->toBe(SubscriptionRevenueSchedule::STATUS_PENDING);
    });

    it('changePlan & previewProration menolak paket perusahaan lain (403) tanpa mengubah langganan', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchA = ccsBranch($companyA);
        $planA = SubscriptionPlan::factory()->create(['company_id' => $companyA->id, 'is_active' => true]);
        $planB = SubscriptionPlan::factory()->create(['company_id' => $companyB->id, 'is_active' => true]);
        $subscription = CustomerSubscription::factory()->active()->create([
            'company_id' => $companyA->id, 'branch_id' => $branchA->id, 'subscription_plan_id' => $planA->id,
        ]);

        Sanctum::actingAs(ccsUser($companyA, ['subscription', 'subscription.manage_lifecycle', 'view_all_branches']));

        foreach (['change-plan', 'preview-proration'] as $action) {
            postJson("/api/subscriptions/{$subscription->ulid}/{$action}", ['subscription_plan_id' => $planB->id])
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        expect((int) $subscription->fresh()->subscription_plan_id)->toBe($planA->id);
    });

    it('SubscriptionBillingRunController: preview/execute hanya memproses langganan jatuh tempo perusahaan aktif', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $planB = SubscriptionPlan::factory()->create(['company_id' => $companyB->id, 'is_active' => true]);
        $due = CustomerSubscription::factory()->active()->create([
            'company_id' => $companyB->id, 'branch_id' => $branchB->id, 'subscription_plan_id' => $planB->id,
            'start_date' => '2026-01-01', 'next_billing_date' => '2026-02-01',
        ]);

        Sanctum::actingAs(ccsUser($companyA, ['subscription', 'subscription.run_billing', 'view_all_branches']));

        expect(postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '2026-03-01'])->assertOk()->json('data.count'))->toBe(0);
        postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2026-03-01'])->assertOk();
        expect($due->fresh()->next_billing_date->toDateString())->toBe('2026-02-01')
            ->and(SubscriptionBillingRecord::query()->where('customer_subscription_id', $due->id)->exists())->toBeFalse();
    });
});

describe('Review PR #1137: ResolvesCompanyScope, jurnal, dan laporan', function () {
    it('cabang/gudang legacy tanpa company_id (perusahaan default) tidak bisa dipasang perusahaan B (403)', function () {
        [$companyA, $companyB] = ccsCompanies();
        $legacyBranch = ccsBranch($companyA);
        Branch::query()->whereKey($legacyBranch->id)->update(['company_id' => null]);
        $legacyWarehouse = Warehouse::factory()->create(['branch_id' => null]);
        Warehouse::query()->whereKey($legacyWarehouse->id)->update(['company_id' => null, 'branch_id' => null]);
        $product = Product::factory()->create(['branch_id' => ccsBranch($companyB)->id]);

        Sanctum::actingAs(ccsUser($companyB, ['warehouse', 'warehouse.create', 'warehouse_reorder_point', 'warehouse_reorder_point.create', 'view_all_branches']));

        postJson('/api/warehouses', ['name' => 'Gudang Legacy', 'code' => 'GDG-LGC', 'branch_id' => $legacyBranch->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/warehouse-reorder-points', ['warehouse_id' => $legacyWarehouse->id, 'product_id' => $product->id, 'min_qty' => 5, 'reorder_qty' => 10])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect(Warehouse::query()->where('code', 'GDG-LGC')->exists())->toBeFalse();
    });

    it('PostingJournalController::post tidak memposting draft perusahaan lain', function () {
        [$companyA, $companyB] = ccsCompanies();
        $draftB = JournalEntry::factory()->create(['company_id' => $companyB->id, 'status' => 'draft', 'branch_id' => null]);

        Sanctum::actingAs(ccsUser($companyA, ['posting_journal', 'posting_journal.edit', 'view_all_branches']));

        postJson('/api/posting-journals/post', ['ids' => [$draftB->id]])->assertOk()->assertJsonPath('success_count', 0);
        expect($draftB->fresh()->status)->toBe('draft');
    });

    it('RecurringJournalController::execute atas template perusahaan lain 403 tanpa membuat jurnal', function () {
        [$companyA, $companyB] = ccsCompanies();
        $templateB = RecurringJournal::factory()->create(['company_id' => $companyB->id, 'is_active' => true]);
        $before = JournalEntry::query()->count();

        Sanctum::actingAs(ccsUser($companyA, ['recurring_journal', 'recurring_journal.edit', 'view_all_branches']));

        postJson("/api/recurring-journals/{$templateB->getRouteKey()}/execute")
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect(JournalEntry::query()->count())->toBe($before);
    });

    it('ReportController: company_id asing tetap 403 tanpa tahun fiskal dan pada semua endpoint export', function () {
        Excel::fake();
        [$companyA, $companyB] = ccsCompanies();
        Sanctum::actingAs(ccsUser($companyA, ['trial_balance_report', 'balance_sheet_report', 'income_statement_report', 'cash_flow_report', 'comparative_report', 'view_all_branches']));

        // Tanpa tahun fiskal terpilih (fiscal_year_id tidak valid -> tidak ada data) permintaan tetap ditolak 403.
        FiscalYear::query()->delete();
        getJson("/api/reports/trial-balance?company_id={$companyB->id}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $fiscalYear = FiscalYear::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
        $previousYear = FiscalYear::factory()->create(['start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'status' => 'open']);
        foreach (['trial-balance', 'balance-sheet', 'income-statement', 'profit-loss-by-department', 'cash-flow', 'comparative'] as $report) {
            postJson("/api/reports/{$report}/export?company_id={$companyB->id}", ['fiscal_year_id' => $fiscalYear->id, 'comparison_year_id' => $previousYear->id])
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }
    });
});

describe('Review PR #1137: impor Asset/Supplier tidak menimpa atau membuat data lintas perusahaan', function () {
    beforeEach(function () {
        config()->set('uploads.disk', 'local');
        config()->set('uploads.chunks_disk', 'local');
        Storage::fake('local');
    });

    it('AssetController::import: kode aset milik perusahaan B tidak ditimpa, cabang dan lokasi B tidak dikenali, aset baru milik perusahaan aktif', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $branchA = ccsBranch($companyA);
        $category = AssetCategory::factory()->create();
        $assetB = Asset::factory()->create(['branch_id' => $branchB->id, 'asset_code' => 'AST-B-001', 'name' => 'Aset Perusahaan B']);
        $locationB = AssetLocation::factory()->create(['branch_id' => $branchB->id, 'name' => 'Gudang Perusahaan B']);

        $user = ccsUser($companyA, ['asset', 'asset.create', 'view_all_branches']);
        Sanctum::actingAs($user);

        $csv = implode("\n", [
            'asset_code,name,asset_category,branch,location,purchase_date,purchase_cost,currency,status',
            "AST-B-001,Aset A Berkode Sama,{$category->name},{$branchA->name},,2026-01-01,1000000,IDR,active",
            "AST-A-001,Aset Baru A,{$category->name},{$branchA->name},,2026-01-01,2000000,IDR,active",
            "AST-A-002,Aset Cabang B,{$category->name},{$branchB->name},,2026-01-01,3000000,IDR,active",
            "AST-A-003,Aset Lokasi B,{$category->name},{$branchA->name},{$locationB->name},2026-01-01,3000000,IDR,active",
        ]);

        $summary = postJson('/api/assets/import', [
            'upload_id' => completedChunkedUpload($user, 'import_spreadsheet', 'assets.csv', 'text/plain', $csv)->id,
        ])->assertOk()->json();

        expect($summary['errors'])->not->toBe([])
            ->and($summary['imported'])->toBe(2)->and($summary['skipped'])->toBe(2)
            ->and($assetB->fresh()->name)->toBe('Aset Perusahaan B')
            ->and((int) $assetB->fresh()->company_id)->toBe($companyB->id)
            ->and(Asset::query()->where('asset_code', 'AST-B-001')->where('company_id', $companyA->id)->value('name'))->toBe('Aset A Berkode Sama')
            ->and((int) Asset::query()->where('asset_code', 'AST-A-001')->value('company_id'))->toBe($companyA->id)
            ->and(Asset::query()->whereIn('asset_code', ['AST-A-002', 'AST-A-003'])->exists())->toBeFalse();
    });

    it('SupplierController::import: email milik perusahaan B tidak ditimpa, cabang B tidak dikenali, pemasok baru milik perusahaan aktif', function () {
        [$companyA, $companyB] = ccsCompanies();
        $branchB = ccsBranch($companyB);
        $category = SupplierCategory::factory()->create(['name' => 'Kategori Umum']);
        $supplierB = Supplier::factory()->create(['branch_id' => $branchB->id, 'email' => 'b@perusahaan.contoh', 'name' => 'Pemasok B']);

        $user = ccsUser($companyA, ['supplier', 'supplier.create', 'view_all_branches']);
        Sanctum::actingAs($user);

        $csv = implode("\n", [
            'name,email,phone,address,branch,category,status',
            'Pemasok A Beremail Sama,b@perusahaan.contoh,0812345,Jl. Contoh 1,,Kategori Umum,active',
            'Pemasok Baru A,a@perusahaan.contoh,0812345,Jl. Contoh 2,,Kategori Umum,active',
            "Pemasok Cabang B,c@perusahaan.contoh,0812345,Jl. Contoh 3,{$branchB->name},Kategori Umum,active",
        ]);

        $summary = postJson('/api/suppliers/import', [
            'upload_id' => completedChunkedUpload($user, 'import_spreadsheet', 'suppliers.csv', 'text/plain', $csv)->id,
        ])->assertOk()->json();

        expect($summary['imported'])->toBe(2)
            ->and($supplierB->fresh()->name)->toBe('Pemasok B')
            ->and((int) $supplierB->fresh()->company_id)->toBe($companyB->id)
            ->and(Supplier::query()->where('email', 'b@perusahaan.contoh')->where('company_id', $companyA->id)->value('name'))->toBe('Pemasok A Beremail Sama')
            ->and((int) Supplier::query()->where('email', 'a@perusahaan.contoh')->value('company_id'))->toBe($companyA->id)
            ->and(Supplier::query()->where('email', 'c@perusahaan.contoh')->exists())->toBeFalse()
            ->and($category->id)->not->toBeNull();
    });
});
