<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\TaxInvoice;
use App\Models\Warehouse;
use App\Models\WithholdingTaxSlip;
use App\Services\Assistant\Tools\DraftSalesOrderTool;
use App\Services\Assistant\Tools\PayrollSummaryTool;
use App\Services\Assistant\Tools\StockOnHandTool;
use App\Services\Assistant\Tools\TaxComplianceSummaryTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('security');

/**
 * PoC regresi #1178: isolasi multi-perusahaan & cabang pada HR/Payroll/Pajak dan tool Asisten AI.
 * Perusahaan A = perusahaan user (dibuat pertama => default). Perusahaan B = perusahaan asing.
 *
 * @return array{a: Company, b: Company, branchA: Branch, branchA2: Branch, branchB: Branch}
 */
function tenantWorld(): array
{
    $branchA = Branch::factory()->create();
    $companyA = Company::query()->findOrFail($branchA->company_id);
    $companyB = Company::factory()->create();

    return [
        'a' => $companyA,
        'b' => $companyB,
        'branchA' => $branchA,
        'branchA2' => Branch::factory()->create(['company_id' => $companyA->id]),
        'branchB' => Branch::factory()->create(['company_id' => $companyB->id]),
    ];
}

/**
 * Aktor terikat cabang; `$allBranches` memberi `view_all_branches` (tanpa `view_all_companies`).
 *
 * @param  list<string>  $permissions
 */
function tenantActor(array $permissions, Branch $branch, bool $allBranches = true): void
{
    $extra = $allBranches ? ['view_all_branches'] : [];
    Sanctum::actingAs(payrollRunActor([...$permissions, ...$extra], $branch), ['*']);
}

describe('EmployeeSalaryComponent', function () {
    beforeEach(fn () => payrollRunSeedReferenceData());

    it('menolak single-branch user membaca/mengubah komponen gaji karyawan cabang lain', function () {
        $w = tenantWorld();
        $own = payrollRunEmployee($w['branchA']);
        $other = payrollRunEmployee($w['branchA2']);
        $ownComponent = EmployeeSalaryComponent::query()->where('employee_id', $own['employee']->id)->firstOrFail();
        $otherComponent = EmployeeSalaryComponent::query()->where('employee_id', $other['employee']->id)->firstOrFail();

        tenantActor(['hr_payroll', 'hr_payroll.edit'], $w['branchA'], allBranches: false);

        getJson("/api/employee-salary-components/{$ownComponent->ulid}")->assertOk();
        getJson("/api/employee-salary-components/{$otherComponent->ulid}")->assertNotFound();
        putJson("/api/employee-salary-components/{$otherComponent->ulid}", ['amount' => '1.00'])->assertNotFound();
        deleteJson("/api/employee-salary-components/{$otherComponent->ulid}")->assertNotFound();
        postJson('/api/employee-salary-components', [
            'employee_id' => $other['employee']->id,
            'payroll_component_id' => $otherComponent->payroll_component_id,
            'amount' => '1000.00',
            'effective_from' => '2030-01-01',
        ])->assertNotFound();

        $ids = collect(getJson('/api/employee-salary-components')->assertOk()->json('data'))->pluck('employee_id');
        expect($ids)->toContain($own['employee']->id)->not->toContain($other['employee']->id);
        expect(EmployeeSalaryComponent::query()->whereKey($otherComponent->id)->value('amount'))->toBe($otherComponent->amount);
    });

    it('menolak view_all_branches tanpa view_all_companies melintasi perusahaan', function () {
        $w = tenantWorld();
        $own = payrollRunEmployee($w['branchA']);
        $foreign = payrollRunEmployee($w['branchB']);
        $foreignComponent = EmployeeSalaryComponent::query()->where('employee_id', $foreign['employee']->id)->firstOrFail();

        tenantActor(['hr_payroll', 'hr_payroll.edit'], $w['branchA']);

        getJson("/api/employee-salary-components/{$foreignComponent->ulid}")->assertNotFound();
        putJson("/api/employee-salary-components/{$foreignComponent->ulid}", ['amount' => '1.00'])->assertNotFound();
        deleteJson("/api/employee-salary-components/{$foreignComponent->ulid}")->assertNotFound();
        postJson('/api/employee-salary-components', [
            'employee_id' => $foreign['employee']->id,
            'payroll_component_id' => $foreignComponent->payroll_component_id,
            'amount' => '1000.00',
            'effective_from' => '2030-01-01',
        ])->assertNotFound();

        $ids = collect(getJson('/api/employee-salary-components')->assertOk()->json('data'))->pluck('employee_id');
        expect($ids)->toContain($own['employee']->id)->not->toContain($foreign['employee']->id);
    });
});

describe('Payroll run & profil HR', function () {
    beforeEach(fn () => payrollRunSeedReferenceData());

    it('menolak view_all_branches perusahaan A mengakses payroll run perusahaan B', function () {
        $w = tenantWorld();
        $ownRun = payrollRunDraft($w['branchA'], 3, ['company_id' => $w['a']->id]);
        $foreignRun = payrollRunDraft($w['branchB'], 3, ['company_id' => $w['b']->id, 'status' => PayrollRun::STATUS_APPROVED]);

        tenantActor(['hr_payroll', 'hr_payroll.create', 'hr_payroll.edit', 'hr_payroll.calculate', 'hr_payroll.export_bank'], $w['branchA']);

        getJson("/api/payroll-runs/{$ownRun->ulid}")->assertOk();
        getJson("/api/payroll-runs/{$foreignRun->ulid}")->assertNotFound();
        getJson("/api/payroll-runs/{$foreignRun->ulid}/items")->assertNotFound();
        getJson("/api/payroll-runs/{$foreignRun->ulid}/bank-transfer-csv")->assertNotFound();
        postJson("/api/payroll-runs/{$foreignRun->ulid}/calculate")->assertNotFound();
        postJson("/api/payroll-runs/{$foreignRun->ulid}/cancel")->assertNotFound();
        putJson("/api/payroll-runs/{$foreignRun->ulid}", ['notes' => 'x'])->assertNotFound();

        $listed = collect(getJson('/api/payroll-runs')->assertOk()->json('data'))->pluck('ulid');
        expect($listed)->toContain($ownRun->ulid)->not->toContain($foreignRun->ulid);

        getJson("/api/payroll-runs?branch_id={$w['branchB']->id}")->assertForbidden();
        postJson('/api/payroll-runs', [
            'branch_id' => $w['branchB']->id,
            'period_year' => 2026,
            'period_month' => 5,
            'run_type' => 'regular',
        ])->assertForbidden();
    });

    it('menolak reveal dan update profil HR karyawan perusahaan lain', function () {
        $w = tenantWorld();
        $own = payrollRunEmployee($w['branchA']);
        $foreign = payrollRunEmployee($w['branchB']);

        tenantActor(['hr_payroll', 'hr_payroll.edit', 'hr_payroll.view_sensitive', 'employee', 'employee.edit'], $w['branchA']);

        getJson("/api/employees/{$own['employee']->id}/hr-profile?reveal=1")->assertOk();
        getJson("/api/employees/{$foreign['employee']->id}/hr-profile?reveal=1")->assertNotFound();
        getJson("/api/employees/{$foreign['employee']->id}/hr-profile")->assertNotFound();
        putJson("/api/employees/{$foreign['employee']->id}/hr-profile", ['ptkp_status' => 'K/3'])->assertNotFound();
    });
});

describe('Cuti & lembur', function () {
    it('menolak view_all_branches perusahaan A mengakses cuti dan lembur perusahaan B', function () {
        $w = tenantWorld();
        $employeeB = Employee::factory()->create();
        Employment::factory()->withBranch($w['branchB']->id)->create(['employee_id' => $employeeB->id, 'is_current' => true]);

        $leave = LeaveRequest::factory()->create(['employee_id' => $employeeB->id, 'branch_id' => $w['branchB']->id, 'company_id' => $w['b']->id]);
        $overtime = OvertimeRequest::factory()->create(['employee_id' => $employeeB->id, 'branch_id' => $w['branchB']->id, 'company_id' => $w['b']->id]);

        tenantActor(['hr_leave', 'hr_leave.create', 'hr_leave.edit', 'hr_leave.delete', 'hr_leave.approve', 'hr_overtime', 'hr_overtime.create', 'hr_overtime.edit', 'hr_overtime.delete', 'hr_overtime.approve'], $w['branchA']);

        getJson("/api/leave-requests/{$leave->ulid}")->assertNotFound();
        deleteJson("/api/leave-requests/{$leave->ulid}")->assertNotFound();
        postJson("/api/leave-requests/{$leave->ulid}/approve")->assertNotFound();
        getJson("/api/overtime-requests/{$overtime->ulid}")->assertNotFound();
        deleteJson("/api/overtime-requests/{$overtime->ulid}")->assertNotFound();
        postJson("/api/overtime-requests/{$overtime->ulid}/approve")->assertNotFound();

        expect(collect(getJson('/api/leave-requests')->assertOk()->json('data'))->pluck('ulid'))->not->toContain($leave->ulid);
        expect(collect(getJson('/api/overtime-requests')->assertOk()->json('data'))->pluck('ulid'))->not->toContain($overtime->ulid);

        getJson("/api/leave-requests?branch_id={$w['branchB']->id}")->assertForbidden();
        getJson("/api/overtime-requests?branch_id={$w['branchB']->id}")->assertForbidden();
        postJson('/api/leave-requests', ['employee_id' => $employeeB->id, 'leave_type_id' => 1, 'start_date' => '2026-06-08', 'reason' => 'x'])->assertNotFound();
        postJson('/api/overtime-requests', ['employee_id' => $employeeB->id, 'branch_id' => $w['branchB']->id])->assertForbidden();
    });
});

describe('Pajak & Coretax', function () {
    it('menolak view_all_branches perusahaan A mengakses dokumen pajak perusahaan B', function () {
        $w = tenantWorld();
        $invoiceB = TaxInvoice::factory()->create(['branch_id' => $w['branchB']->id, 'company_id' => $w['b']->id]);
        $invoiceA = TaxInvoice::factory()->create(['branch_id' => $w['branchA']->id, 'company_id' => $w['a']->id]);
        $slipB = WithholdingTaxSlip::factory()->create(['branch_id' => $w['branchB']->id, 'company_id' => $w['b']->id]);

        tenantActor(['tax_report', 'tax_report.create', 'tax_report.edit', 'tax_report.delete'], $w['branchA']);

        getJson("/api/tax-invoices/{$invoiceA->ulid}")->assertOk();
        getJson("/api/tax-invoices/{$invoiceB->ulid}")->assertNotFound();
        deleteJson("/api/tax-invoices/{$invoiceB->ulid}")->assertNotFound();
        postJson("/api/tax-invoices/{$invoiceB->ulid}/cancel")->assertNotFound();
        getJson("/api/withholding-tax-slips/{$slipB->ulid}")->assertNotFound();
        deleteJson("/api/withholding-tax-slips/{$slipB->ulid}")->assertNotFound();

        expect(collect(getJson('/api/tax-invoices')->assertOk()->json('data'))->pluck('ulid'))
            ->toContain($invoiceA->ulid)->not->toContain($invoiceB->ulid);
        expect(collect(getJson('/api/withholding-tax-slips')->assertOk()->json('data'))->pluck('ulid'))->not->toContain($slipB->ulid);

        getJson("/api/tax-invoices?branch_id={$w['branchB']->id}")->assertForbidden();
        getJson("/api/withholding-tax-slips?branch_id={$w['branchB']->id}")->assertForbidden();
        getJson("/api/reports/tax-reconciliation?tax_period_year=2026&tax_period_month=1&branch_id={$w['branchB']->id}")->assertForbidden();
    });

    it('menolak unduhan dan detail batch Coretax perusahaan lain', function () {
        Storage::fake('public');
        $w = tenantWorld();
        Storage::disk('public')->put('coretax/foreign.xml', '<xml/>');
        $batchB = CoretaxExportBatch::factory()->create([
            'branch_id' => $w['branchB']->id,
            'company_id' => $w['b']->id,
            'status' => CoretaxExportBatch::STATUS_COMPLETED,
            'storage_disk' => 'public',
            'storage_path' => 'coretax/foreign.xml',
        ]);

        tenantActor(['coretax_export', 'coretax_export.create'], $w['branchA']);

        get("/api/coretax-exports/{$batchB->ulid}/download")->assertNotFound();
        getJson("/api/coretax-exports/{$batchB->ulid}")->assertNotFound();
        expect(collect(getJson('/api/coretax-exports')->assertOk()->json('data'))->pluck('ulid'))->not->toContain($batchB->ulid);
        getJson("/api/coretax-exports?branch_id={$w['branchB']->id}")->assertForbidden();
    });
});

describe('Tool Asisten AI', function () {
    /** @param class-string $tool */
    function tenantToolRegistry(string $tool): ToolRegistry
    {
        $registry = new ToolRegistry;
        $registry->register(app($tool));

        return $registry;
    }

    it('payroll_summary dan tax_compliance_summary tidak membocorkan data perusahaan lain', function () {
        payrollRunSeedReferenceData();
        $w = tenantWorld();
        payrollRunDraft($w['branchA'], 3, ['company_id' => $w['a']->id, 'total_gross' => '1111101.00', 'status' => PayrollRun::STATUS_CALCULATED]);
        payrollRunDraft($w['branchB'], 3, ['company_id' => $w['b']->id, 'total_gross' => '2222202.00', 'status' => PayrollRun::STATUS_CALCULATED]);
        TaxInvoice::factory()->create(['branch_id' => $w['branchA']->id, 'company_id' => $w['a']->id, 'tax_period_year' => 2026, 'tax_period_month' => 3, 'dpp_idr' => '3333303.00']);
        TaxInvoice::factory()->create(['branch_id' => $w['branchB']->id, 'company_id' => $w['b']->id, 'tax_period_year' => 2026, 'tax_period_month' => 3, 'dpp_idr' => '4444404.00']);

        $user = payrollRunActor(['hr_payroll', 'tax_report', 'view_all_branches'], $w['branchA']);

        $payroll = (string) json_encode(tenantToolRegistry(PayrollSummaryTool::class)->invoke('payroll_summary', $user, ['year' => 2026])->data);
        expect($payroll)->toContain('1111101.00')->not->toContain('2222202.00');

        $tax = (string) json_encode(tenantToolRegistry(TaxComplianceSummaryTool::class)->invoke('tax_compliance_summary', $user, ['period_year' => 2026, 'period_month' => 3])->data);
        expect($tax)->toContain('3333303.00')->not->toContain('4444404.00');

        foreach ([['payroll_summary', PayrollSummaryTool::class], ['tax_compliance_summary', TaxComplianceSummaryTool::class]] as [$name, $class]) {
            try {
                tenantToolRegistry($class)->invoke($name, $user, ['branch_id' => $w['branchB']->id]);
                $this->fail("{$name} harus menolak branch_id perusahaan lain.");
            } catch (ApiErrorException $e) {
                expect($e->getStatusCode())->toBe(403);
            }
        }
    });

    it('stock_on_hand tidak membocorkan stok dan menolak gudang perusahaan lain', function () {
        $w = tenantWorld();
        $warehouseA = Warehouse::factory()->create(['branch_id' => $w['branchA']->id]);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $w['branchB']->id]);
        $productA = Product::factory()->create(['name' => 'Produk Stok Alfa', 'branch_id' => null, 'company_id' => $w['a']->id]);
        $productB = Product::factory()->create(['name' => 'Produk Stok Beta', 'branch_id' => null, 'company_id' => $w['b']->id]);
        StockMovement::factory()->create(['product_id' => $productA->id, 'warehouse_id' => $warehouseA->id, 'company_id' => $w['a']->id, 'quantity_in' => 10, 'quantity_out' => 0, 'balance_after' => 10]);
        StockMovement::factory()->create(['product_id' => $productB->id, 'warehouse_id' => $warehouseB->id, 'company_id' => $w['b']->id, 'quantity_in' => 10, 'quantity_out' => 0, 'balance_after' => 10]);

        $user = payrollRunActor(['stock_monitor', 'view_all_branches'], $w['branchA']);
        $registry = tenantToolRegistry(StockOnHandTool::class);

        $json = (string) json_encode($registry->invoke('stock_on_hand', $user, [])->data);
        expect($json)->toContain('Produk Stok Alfa')->not->toContain('Produk Stok Beta');

        try {
            $registry->invoke('stock_on_hand', $user, ['warehouse_id' => $warehouseB->id]);
            $this->fail('stock_on_hand harus menolak gudang perusahaan lain.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403);
        }
    });

    it('draft_sales_order tidak mencocokkan produk global milik perusahaan lain', function () {
        $w = tenantWorld();
        Product::factory()->create(['code' => 'SEC-GLOBAL-A', 'name' => 'Produk Global Alfa', 'branch_id' => null, 'company_id' => $w['a']->id, 'status' => 'active']);
        Product::factory()->create(['code' => 'SEC-GLOBAL-B', 'name' => 'Produk Global Beta', 'branch_id' => null, 'company_id' => $w['b']->id, 'status' => 'active']);

        $user = payrollRunActor(['sales_order.create', 'view_all_branches'], $w['branchA']);
        $registry = tenantToolRegistry(DraftSalesOrderTool::class);

        $own = $registry->invoke('draft_sales_order', $user, ['items' => [['product_query' => 'Produk Global Alfa', 'quantity' => 1]]])->data;
        expect($own['draft_action']['prefill']['items'])->toHaveCount(1);

        $foreign = $registry->invoke('draft_sales_order', $user, ['items' => [['product_query' => 'Produk Global Beta', 'quantity' => 1]]])->data;
        expect($foreign['draft_action']['prefill']['items'])->toBe([])
            ->and((string) json_encode($foreign))->not->toContain('SEC-GLOBAL-B');
    });
});
