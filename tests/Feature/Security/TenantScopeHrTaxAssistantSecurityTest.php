<?php

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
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
use Illuminate\Testing\TestResponse;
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

/**
 * Karyawan perusahaan asing (penempatan aktif di cabang B).
 */
function tenantForeignEmployee(Branch $branch): Employee
{
    $employee = Employee::factory()->create();
    Employment::factory()->withBranch($branch->id)->create(['employee_id' => $employee->id, 'is_current' => true]);

    return $employee;
}

describe('Absensi lintas perusahaan', function () {
    it('menolak tamper company_id dan mengisolasi seluruh endpoint absensi untuk view_all_branches', function () {
        $w = tenantWorld();
        $own = tenantForeignEmployee($w['branchA']);
        $foreign = tenantForeignEmployee($w['branchB']);
        $ownRecord = AttendanceRecord::factory()->create(['employee_id' => $own->id, 'branch_id' => $w['branchA']->id, 'attendance_date' => '2026-05-04']);
        $foreignRecord = AttendanceRecord::factory()->create(['employee_id' => $foreign->id, 'branch_id' => $w['branchB']->id, 'attendance_date' => '2026-05-04']);

        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_attendance.delete'], $w['branchA']);

        // Baca
        expect(collect(getJson('/api/attendance-records')->assertOk()->json('data'))->pluck('id'))
            ->toContain($ownRecord->id)->not->toContain($foreignRecord->id);
        getJson("/api/attendance-records/{$ownRecord->ulid}")->assertOk();
        getJson("/api/attendance-records/{$foreignRecord->ulid}")->assertNotFound();
        $summary = collect(getJson('/api/attendance-records/monthly-summary?year=2026&month=5')->assertOk()->json('data'))->pluck('employee_id');
        expect($summary)->toContain($own->id)->not->toContain($foreign->id);

        // Tulis pada record asing
        putJson("/api/attendance-records/{$foreignRecord->ulid}", ['notes' => 'x'])->assertNotFound();
        deleteJson("/api/attendance-records/{$foreignRecord->ulid}")->assertNotFound();

        // Tamper company_id pada record sendiri -> 403, company_id tidak berubah.
        putJson("/api/attendance-records/{$ownRecord->ulid}", ['company_id' => $w['b']->id, 'notes' => 'tamper'])->assertForbidden();
        putJson("/api/attendance-records/{$ownRecord->ulid}", ['company_id' => (string) $w['b']->id])->assertForbidden();
        expect($ownRecord->fresh()->company_id)->toBe($w['a']->id);

        // company_id sendiri diizinkan tetapi tetap perusahaan aktif.
        putJson("/api/attendance-records/{$ownRecord->ulid}", ['company_id' => $w['a']->id, 'notes' => 'ok'])->assertOk();
        expect($ownRecord->fresh()->company_id)->toBe($w['a']->id);

        // Store/bulk dengan company_id asing -> 403.
        postJson('/api/attendance-records', [
            'employee_id' => $own->id,
            'branch_id' => $w['branchA']->id,
            'company_id' => $w['b']->id,
            'attendance_date' => '2026-05-05',
        ])->assertForbidden();

        expect(AttendanceRecord::query()->whereKey($foreignRecord->id)->exists())->toBeTrue();
    });

    it('menjawab 404 (bukan 422 duplicate date) untuk employee_id asing pada store/update/bulk', function () {
        $w = tenantWorld();
        $own = tenantForeignEmployee($w['branchA']);
        $foreign = tenantForeignEmployee($w['branchB']);
        $ownRecord = AttendanceRecord::factory()->create(['employee_id' => $own->id, 'branch_id' => $w['branchA']->id, 'attendance_date' => '2026-05-04']);
        AttendanceRecord::factory()->create(['employee_id' => $foreign->id, 'branch_id' => $w['branchB']->id, 'attendance_date' => '2026-05-11']);

        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit'], $w['branchA']);

        // Tanggal bentrok dengan absensi karyawan asing: harus 404, bukan 422 attendance_date.
        postJson('/api/attendance-records', [
            'employee_id' => $foreign->id,
            'branch_id' => $w['branchA']->id,
            'attendance_date' => '2026-05-11',
        ])->assertNotFound();

        putJson("/api/attendance-records/{$ownRecord->ulid}", [
            'employee_id' => $foreign->id,
            'attendance_date' => '2026-05-11',
        ])->assertNotFound();

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $foreign->id,
            'branch_id' => $w['branchA']->id,
            'attendance_date' => '2026-05-11',
        ]]])->assertNotFound();

        // Cabang asing pada baris bulk dengan karyawan sendiri -> 404 sebelum validasi.
        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $own->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => 'bukan-tanggal',
        ]]])->assertNotFound();

        // ID karyawan tak ada seragam dengan karyawan asing.
        postJson('/api/attendance-records', [
            'employee_id' => 9999999,
            'branch_id' => $w['branchA']->id,
            'attendance_date' => '2026-05-11',
        ])->assertNotFound();

        // Baris sendiri tetap tervalidasi normal (422 duplikat).
        postJson('/api/attendance-records', [
            'employee_id' => $own->id,
            'branch_id' => $w['branchA']->id,
            'attendance_date' => '2026-05-04',
        ])->assertUnprocessable();

        // Bulk valid untuk karyawan sendiri tetap berhasil.
        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $own->id,
            'branch_id' => $w['branchA']->id,
            'attendance_date' => '2026-05-12',
        ]]])->assertCreated();
        expect(AttendanceRecord::query()->where('employee_id', $own->id)->where('attendance_date', '2026-05-12')->value('company_id'))->toBe($w['a']->id);
    });
});

describe('Saldo cuti lintas perusahaan', function () {
    it('mengisolasi saldo cuti perusahaan lain untuk view_all_branches', function () {
        $w = tenantWorld();
        $own = tenantForeignEmployee($w['branchA']);
        $foreign = tenantForeignEmployee($w['branchB']);
        $type = LeaveType::factory()->create();
        $ownBalance = EmployeeLeaveBalance::factory()->create(['employee_id' => $own->id, 'leave_type_id' => $type->id, 'year' => 2026]);
        $foreignBalance = EmployeeLeaveBalance::factory()->create(['employee_id' => $foreign->id, 'leave_type_id' => $type->id, 'year' => 2026]);

        tenantActor(['hr_leave', 'hr_leave.create', 'hr_leave.edit', 'hr_leave.delete'], $w['branchA']);

        getJson("/api/employee-leave-balances/{$ownBalance->ulid}")->assertOk();
        getJson("/api/employee-leave-balances/{$foreignBalance->ulid}")->assertNotFound();
        putJson("/api/employee-leave-balances/{$foreignBalance->ulid}", ['entitled_days' => '99.00'])->assertNotFound();
        deleteJson("/api/employee-leave-balances/{$foreignBalance->ulid}")->assertNotFound();
        postJson('/api/employee-leave-balances', [
            'employee_id' => $foreign->id,
            'leave_type_id' => $type->id,
            'year' => 2027,
            'entitled_days' => '12.00',
        ])->assertNotFound();

        expect(collect(getJson('/api/employee-leave-balances')->assertOk()->json('data'))->pluck('id'))
            ->toContain($ownBalance->id)->not->toContain($foreignBalance->id);
        expect($foreignBalance->fresh()->entitled_days)->toBe($foreignBalance->entitled_days);
    });
});

describe('Anti-oracle 422 lintas perusahaan', function () {
    beforeEach(fn () => payrollRunSeedReferenceData());

    it('komponen gaji: payload tidak valid untuk employee_id asing tetap 404', function () {
        $w = tenantWorld();
        $foreign = payrollRunEmployee($w['branchB']);
        $foreignComponent = EmployeeSalaryComponent::query()->where('employee_id', $foreign['employee']->id)->firstOrFail();

        tenantActor(['hr_payroll', 'hr_payroll.edit'], $w['branchA']);

        postJson('/api/employee-salary-components', [
            'employee_id' => $foreign['employee']->id,
            'payroll_component_id' => $foreignComponent->payroll_component_id,
            'amount' => -1,
            'effective_from' => 'bukan-tanggal',
        ])->assertNotFound();
        putJson("/api/employee-salary-components/{$foreignComponent->ulid}", ['amount' => -1])->assertNotFound();
    });

    it('faktur pajak: nomor bertabrakan milik perusahaan lain tidak menjadi oracle 422', function () {
        $w = tenantWorld();
        $foreignInvoice = CustomerInvoice::factory()->create(['branch_id' => $w['branchB']->id]);
        TaxInvoice::factory()->create([
            'branch_id' => $w['branchB']->id,
            'company_id' => $w['b']->id,
            'tax_invoice_number' => '010-26.77777777',
        ]);

        tenantActor(['tax_report', 'tax_report.create'], $w['branchA']);

        postJson('/api/tax-invoices', [
            'source_type' => CustomerInvoice::class,
            'source_id' => $foreignInvoice->id,
            'tax_invoice_number' => '010-26.77777777',
            'tax_date' => '2026-03-15',
        ])->assertNotFound();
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

/**
 * Dunia dengan ID kecil deterministik agar `true` (parsed `1` oleh rule `integer`) menunjuk Perusahaan/Cabang/Karyawan #1.
 * Perusahaan A (id 1, default) memiliki Cabang #1 & Karyawan #1; Perusahaan B (id 2) = perusahaan user.
 *
 * @return array{a: Company, b: Company, branchA: Branch, branchB: Branch, employeeA: Employee, employeeB: Employee}
 */
function tenantParserWorld(): array
{
    // Perusahaan default (id 1) berasal dari migrasi; perusahaan B dibuat baru sebagai perusahaan user.
    $companyA = Company::query()->findOrFail(1);
    $companyB = Company::factory()->create();
    $branchA = Branch::factory()->create(['id' => 1, 'company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $employeeA = Employee::factory()->create(['id' => 1]);
    $employeeB = Employee::factory()->create();
    Employment::factory()->withBranch($branchA->id)->create(['employee_id' => $employeeA->id, 'company_id' => $companyA->id, 'is_current' => true]);
    Employment::factory()->withBranch($branchB->id)->create(['employee_id' => $employeeB->id, 'company_id' => $companyB->id, 'is_current' => true]);

    return ['a' => $companyA, 'b' => $companyB, 'branchA' => $branchA, 'branchB' => $branchB, 'employeeA' => $employeeA, 'employeeB' => $employeeB];
}

/**
 * Kirim JSON mentah dengan `JSON_PRESERVE_ZERO_FRACTION` sehingga `(float) 1` benar-benar terkirim sebagai `1.0` di wire
 * (bukan `1`), dan PHP menerima `float` nyata pada payload.
 *
 * @param  array<string, mixed>  $payload
 */
function tenantRawJson(string $method, string $uri, array $payload): TestResponse
{
    return test()->call(
        $method,
        $uri,
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
    );
}

describe('Parser differential integer (#1189)', function () {
    it('menolak company_id "+id", "id.0", dan true menuju perusahaan lain pada absensi dan lembur', function () {
        $w = tenantParserWorld();
        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_overtime', 'hr_overtime.create', 'hr_payroll', 'hr_payroll.edit'], $w['branchB']);
        $ownRecord = AttendanceRecord::factory()->create(['employee_id' => $w['employeeB']->id, 'branch_id' => $w['branchB']->id, 'attendance_date' => '2026-05-04']);

        // Perusahaan A = id 1: `true` -> 1, "+1" -> 1, 1.0 -> 1 semuanya menunjuk perusahaan A.
        foreach (['+' . $w['a']->id, (float) $w['a']->id, true] as $tamper) {
            tenantRawJson('POST', '/api/attendance-records', [
                'employee_id' => $w['employeeB']->id,
                'branch_id' => $w['branchB']->id,
                'company_id' => $tamper,
                'attendance_date' => '2026-05-05',
            ])->assertForbidden();

            tenantRawJson('PUT', "/api/attendance-records/{$ownRecord->ulid}", ['company_id' => $tamper])->assertForbidden();

            tenantRawJson('POST', '/api/overtime-requests', [
                'employee_id' => $w['employeeB']->id,
                'branch_id' => $w['branchB']->id,
                'company_id' => $tamper,
            ])->assertForbidden();
        }

        expect($ownRecord->fresh()->company_id)->toBe($w['b']->id);
        expect(AttendanceRecord::query()->where('attendance_date', '2026-05-05')->exists())->toBeFalse();
    });

    it('menolak branch_id true menuju Cabang #1 perusahaan lain', function () {
        $w = tenantParserWorld();
        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_overtime', 'hr_overtime.create'], $w['branchB']);
        $ownRecord = AttendanceRecord::factory()->create(['employee_id' => $w['employeeB']->id, 'branch_id' => $w['branchB']->id, 'attendance_date' => '2026-05-04']);

        postJson('/api/attendance-records', [
            'employee_id' => $w['employeeB']->id,
            'branch_id' => true,
            'attendance_date' => '2026-05-05',
        ])->assertForbidden();

        putJson("/api/attendance-records/{$ownRecord->ulid}", ['branch_id' => true])->assertForbidden();

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $w['employeeB']->id,
            'branch_id' => true,
            'attendance_date' => '2026-05-06',
        ]]])->assertNotFound();

        postJson('/api/overtime-requests', [
            'employee_id' => $w['employeeB']->id,
            'branch_id' => true,
        ])->assertForbidden();

        expect($ownRecord->fresh()->branch_id)->toBe($w['branchB']->id);
        expect(AttendanceRecord::query()->whereIn('attendance_date', ['2026-05-05', '2026-05-06'])->exists())->toBeFalse();
    });

    it('menjawab 404 untuk employee_id true menuju Karyawan #1 perusahaan lain pada absensi, komponen gaji, dan lembur', function () {
        $w = tenantParserWorld();
        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_overtime', 'hr_overtime.create', 'hr_payroll', 'hr_payroll.edit'], $w['branchB']);
        $ownRecord = AttendanceRecord::factory()->create(['employee_id' => $w['employeeB']->id, 'branch_id' => $w['branchB']->id, 'attendance_date' => '2026-05-04']);
        AttendanceRecord::factory()->create(['employee_id' => $w['employeeA']->id, 'branch_id' => $w['branchA']->id, 'attendance_date' => '2026-05-11']);

        postJson('/api/attendance-records', [
            'employee_id' => true,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-11',
        ])->assertNotFound();

        putJson("/api/attendance-records/{$ownRecord->ulid}", ['employee_id' => true, 'attendance_date' => '2026-05-11'])->assertNotFound();

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => true,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-11',
        ]]])->assertNotFound();

        postJson('/api/employee-salary-components', [
            'employee_id' => true,
            'payroll_component_id' => 1,
            'amount' => '1000.00',
            'effective_from' => '2030-01-01',
        ])->assertNotFound();

        postJson('/api/overtime-requests', [
            'employee_id' => true,
            'branch_id' => $w['branchB']->id,
        ])->assertNotFound();

        expect(AttendanceRecord::query()->where('employee_id', $w['employeeA']->id)->count())->toBe(1);
    });

    it('menolak "+id", "id.0", dan "0id" pada employee_id sebagai 422 (StrictIntegerRule) tanpa 500', function () {
        $w = tenantParserWorld();
        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_overtime', 'hr_overtime.create', 'hr_payroll', 'hr_payroll.edit'], $w['branchB']);

        // Varian string; float nyata (`2.0`) diuji terpisah lewat JSON mentah di bawah.
        foreach (['+' . $w['employeeB']->id, '0' . $w['employeeB']->id, $w['employeeB']->id . '.0'] as $value) {
            postJson('/api/attendance-records', [
                'employee_id' => $value,
                'branch_id' => $w['branchB']->id,
                'attendance_date' => '2026-05-05',
            ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

            postJson('/api/overtime-requests', [
                'employee_id' => $value,
                'branch_id' => $w['branchB']->id,
            ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        }

        // Float JSON nyata (`2.0`) pada karyawan sendiri: ditolak StrictIntegerRule sebagai 422, bukan diterima/500.
        tenantRawJson('POST', '/api/attendance-records', [
            'employee_id' => (float) $w['employeeB']->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-05',
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        // `"+<id>"` yang menunjuk karyawan asing: 404 seragam dari EnforcesEmployeeScope (tanpa oracle).
        postJson('/api/attendance-records', [
            'employee_id' => '+' . $w['employeeA']->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-05',
        ])->assertNotFound();

        // `"<id>.0"` (string) menuju karyawan asing ditolak rule sebagai 422.
        postJson('/api/attendance-records', [
            'employee_id' => $w['employeeA']->id . '.0',
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-05',
        ])->assertUnprocessable()->assertJsonValidationErrors('employee_id');

        // Float JSON nyata `1.0` menuju Karyawan #1 perusahaan lain: 404 seragam; `branch_id: 1.0` menuju Cabang #1 asing: 403/404.
        tenantRawJson('POST', '/api/attendance-records', [
            'employee_id' => (float) $w['employeeA']->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-05',
        ])->assertNotFound();

        expect(tenantRawJson('POST', '/api/attendance-records', [
            'employee_id' => $w['employeeB']->id,
            'branch_id' => (float) $w['branchA']->id,
            'attendance_date' => '2026-05-05',
        ])->status())->toBeIn([403, 404]);

        expect(AttendanceRecord::query()->count())->toBe(0);
    });

    it('memperlakukan cabang legacy company_id null sebagai perusahaan default (404 untuk perusahaan lain)', function () {
        $w = tenantParserWorld();
        // Cabang legacy tanpa company_id = perusahaan default (A); employments.company_id NOT NULL sehingga
        // penempatan legacy mengikuti cabangnya.
        $legacyBranch = Branch::factory()->create(['company_id' => null]);
        $legacyEmployee = Employee::factory()->create();
        Employment::factory()->withBranch($legacyBranch->id)->create(['employee_id' => $legacyEmployee->id, 'company_id' => $w['a']->id, 'is_current' => true]);
        $legacyRecord = AttendanceRecord::factory()->create(['employee_id' => $legacyEmployee->id, 'branch_id' => $legacyBranch->id, 'company_id' => null, 'attendance_date' => '2026-05-04']);

        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_overtime', 'hr_overtime.create'], $w['branchB']);

        getJson("/api/attendance-records/{$legacyRecord->ulid}")->assertNotFound();
        putJson("/api/attendance-records/{$legacyRecord->ulid}", ['notes' => 'x'])->assertNotFound();

        postJson('/api/attendance-records', [
            'employee_id' => $legacyEmployee->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-04',
        ])->assertNotFound();

        postJson('/api/attendance-records', [
            'employee_id' => $w['employeeB']->id,
            'branch_id' => $legacyBranch->id,
            'attendance_date' => '2026-05-12',
        ])->assertForbidden();

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $w['employeeB']->id,
            'branch_id' => $legacyBranch->id,
            'attendance_date' => '2026-05-12',
        ]]])->assertStatus(404);

        postJson('/api/overtime-requests', [
            'employee_id' => $legacyEmployee->id,
            'branch_id' => $w['branchB']->id,
        ])->assertNotFound();

        expect($legacyRecord->fresh()->notes)->toBe($legacyRecord->notes);
    });

    it('menjawab 404 seragam untuk cabang bulk yang tidak ada (tanpa oracle keberadaan cabang)', function () {
        $w = tenantParserWorld();
        tenantActor(['hr_attendance', 'hr_attendance.create'], $w['branchB']);

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $w['employeeB']->id,
            'branch_id' => 9999999,
            'attendance_date' => '2026-05-12',
        ]]])->assertNotFound();
    });

    it('bulk upsert tidak membajak record absensi perusahaan lain', function () {
        $w = tenantParserWorld();
        $foreignRecord = AttendanceRecord::factory()->create(['employee_id' => $w['employeeA']->id, 'branch_id' => $w['branchA']->id, 'attendance_date' => '2026-05-11']);

        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit'], $w['branchB']);

        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $w['employeeA']->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-11',
        ]]])->assertNotFound();

        expect($foreignRecord->fresh()->branch_id)->toBe($w['branchA']->id);
    });

    it('bulk upsert menjawab 404 untuk record existing karyawan sendiri di cabang perusahaan lain (guard bulkStore)', function () {
        $w = tenantParserWorld();
        // Karyawan B (perusahaan user) punya record existing di Cabang A (perusahaan lain) pada tanggal yang sama.
        $existing = AttendanceRecord::factory()->create(['employee_id' => $w['employeeB']->id, 'branch_id' => $w['branchA']->id, 'attendance_date' => '2026-05-11']);

        tenantActor(['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit'], $w['branchB']);

        // Payload lolos authorize() (karyawan & cabang payload milik perusahaan user) sehingga guard existing-record di bulkStore() dieksekusi.
        postJson('/api/attendance-records/bulk', ['records' => [[
            'employee_id' => $w['employeeB']->id,
            'branch_id' => $w['branchB']->id,
            'attendance_date' => '2026-05-11',
        ]]])->assertNotFound();

        expect($existing->fresh()->branch_id)->toBe($w['branchA']->id);
    });
});
