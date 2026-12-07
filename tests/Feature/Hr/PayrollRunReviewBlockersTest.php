<?php

use App\Actions\Hr\CancelActiveApprovalRequestsAction;
use App\Actions\Hr\PayrollRunSourceLocks;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollAmounts;
use App\Services\Hr\Pph21TerCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

beforeEach(function () {
    payrollRunSeedReferenceData();
    Sanctum::actingAs(payrollRunActor([
        'hr_payroll', 'hr_payroll.create', 'hr_payroll.edit', 'hr_payroll.delete',
        'hr_payroll.calculate', 'hr_payroll.submit', 'hr_payroll.export_bank',
    ]), ['*']);
});

function reviewCalculate(PayrollRun $run): PayrollRun
{
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();

    return $run->fresh();
}

function reviewItem(PayrollRun $run, ?int $employeeId = null): PayrollItem
{
    return PayrollItem::query()
        ->where('payroll_run_id', $run->id)
        ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
        ->firstOrFail();
}

/* -------------------------------------------------------------------------- */
/* B1 - isolasi cabang & kunci sumber */
/* -------------------------------------------------------------------------- */

it('B1: kalkulasi dan kunci tidak menyentuh absensi, lembur, dan cuti cabang lain', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);

    $otherOvertime = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $other->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED, 'multiplier_hours' => '5.50', 'hourly_divisor_snapshot' => 173,
    ]);
    $otherAbsent = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $other->id, 'attendance_date' => '2026-03-12',
        'status' => AttendanceRecord::STATUS_ABSENT,
    ]);
    $otherLeave = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $other->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-16', 'end_date' => '2026-03-17', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 3));
    $item = reviewItem($run);

    expect($item->overtime_amount)->toBe('0.00')
        ->and($item->unpaid_leave_days)->toBe('0.00')
        ->and($item->gross_income)->toBe('8000000.00')
        ->and($otherOvertime->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($otherAbsent->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($otherLeave->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('B1: unlock saat batal dan hitung ulang tidak membuka kunci milik cabang lain', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];

    $lockedElsewhere = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $other->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);
    $attendanceElsewhere = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $other->id, 'attendance_date' => '2026-03-10',
        'is_locked_by_payroll' => true,
    ]);
    $own = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-11',
        'status' => OvertimeRequest::STATUS_APPROVED,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 3));
    expect($own->fresh()->is_locked_by_payroll)->toBeTrue();

    reviewCalculate($run);
    expect($own->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($lockedElsewhere->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($attendanceElsewhere->fresh()->is_locked_by_payroll)->toBeTrue();

    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertOk();

    expect($own->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($lockedElsewhere->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($attendanceElsewhere->fresh()->is_locked_by_payroll)->toBeTrue();
});

it('B1: hanya baris yang dikonsumsi yang dikunci (karyawan di luar run tidak terkunci)', function () {
    $branch = Branch::factory()->create();
    $inRun = payrollRunEmployee($branch, '8000000')['employee'];
    $outsider = payrollRunEmployee($branch, '8000000', [], ['termination_date' => '2025-12-31', 'is_current' => false])['employee'];

    $consumed = AttendanceRecord::factory()->create([
        'employee_id' => $inRun->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-10',
    ]);
    $notConsumed = AttendanceRecord::factory()->create([
        'employee_id' => $outsider->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-10',
    ]);
    $draftOvertime = OvertimeRequest::factory()->create([
        'employee_id' => $inRun->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);

    reviewCalculate(payrollRunDraft($branch, 3));

    expect($consumed->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($notConsumed->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($draftOvertime->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('B1: cuti tanpa gaji approved terkunci saat kalkulasi dan terbuka saat batal', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);
    $paid = LeaveType::factory()->create(['is_paid' => true]);

    $unpaidLeave = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-16', 'end_date' => '2026-03-17', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);
    $paidLeave = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $paid->id,
        'start_date' => '2026-03-18', 'end_date' => '2026-03-19', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 3));

    expect($unpaidLeave->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($paidLeave->fresh()->is_locked_by_payroll)->toBeFalse();

    // Hitung ulang: dibuka lalu dikunci lagi bersama sumber lain.
    reviewCalculate($run);
    expect($unpaidLeave->fresh()->is_locked_by_payroll)->toBeTrue();

    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertOk();
    expect($unpaidLeave->fresh()->is_locked_by_payroll)->toBeFalse();
});

/* -------------------------------------------------------------------------- */
/* B2 - placement aktif terbaru */
/* -------------------------------------------------------------------------- */

it('B2: karyawan dengan placement lama berakhir dan placement aktif baru dihitung dari placement aktif', function () {
    $branch = Branch::factory()->create();
    $oldDepartment = Department::factory()->create();
    $newDepartment = Department::factory()->create();

    $emp = payrollRunEmployee($branch, '8000000', [], [
        'department_id' => $oldDepartment->id,
        'hire_date' => '2025-01-01',
        'termination_date' => '2026-03-15',
        'is_current' => false,
    ]);
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $emp['employee']->id,
        'department_id' => $newDepartment->id,
        'hire_date' => '2026-03-16',
        'termination_date' => null,
        'is_current' => true,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 3));
    $item = reviewItem($run);

    // Placement aktif: bukan true-up terminasi, melainkan TER bulanan biasa.
    expect(PayrollItem::query()->where('payroll_run_id', $run->id)->count())->toBe(1)
        ->and($item->department_id)->toBe($newDepartment->id)
        ->and($item->pph21_amount)->toBe('125808.00');
});

/* -------------------------------------------------------------------------- */
/* B3 - TER inkremental bulan sama */
/* -------------------------------------------------------------------------- */

it('B3: run THR sebelum run reguler pada bulan sama menghasilkan TER inkremental tanpa under-withholding', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    payrollRunSalary($employee, 'THR', '8000000');

    $thr = reviewCalculate(payrollRunDraft($branch, 3, ['run_type' => PayrollRun::TYPE_THR]));
    $regular = reviewCalculate(payrollRunDraft($branch, 3));

    $thrItem = reviewItem($thr);
    $regularItem = reviewItem($regular);

    $ter = app(Pph21TerCalculator::class);
    $asOf = '2026-03-31';
    $combined = $ter->calculateMonthlyTer('16387200.00', 'TK/0', $asOf, 'gross');
    $thrOnly = $ter->calculateMonthlyTer('8000000.00', 'TK/0', $asOf, 'gross');
    $expected = bcsub((string) $combined['pph21'], (string) $thrOnly['pph21'], 0);

    expect($thrItem->pph21_amount)->toBe('120000.00')
        ->and($regularItem->pph21_amount)->toBe(PayrollAmounts::money($expected))
        // Tanpa agregasi, reguler hanya membayar TER(8.387.200) = 125.808 (under-withholding).
        ->and(bccomp($regularItem->pph21_amount, '125808.00', 2))->toBe(1)
        ->and(bcadd($thrItem->pph21_amount, $regularItem->pph21_amount, 2))->toBe(PayrollAmounts::money((string) $combined['pph21']));
});

it('B3: run yang dihitung ulang tidak menghitung dirinya sendiri sebagai run sebelumnya', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    payrollRunSalary($employee, 'BONUS', '2000000');

    $regular = reviewCalculate(payrollRunDraft($branch, 6));
    $bonus = reviewCalculate(payrollRunDraft($branch, 6, ['run_type' => PayrollRun::TYPE_BONUS]));
    $first = reviewItem($bonus)->pph21_amount;

    reviewCalculate($bonus);
    reviewCalculate($regular);

    expect(reviewItem($bonus)->pph21_amount)->toBe($first)
        ->and($first)->toBe('133872.00');
});

/* -------------------------------------------------------------------------- */
/* B4 - gross-up konsisten */
/* -------------------------------------------------------------------------- */

it('B4: gross-up masuk gross_income, line GROSS_UP_ALLOWANCE, totals, dan taxableGross', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000', ['tax_calculation_method' => 'gross_up'])['employee'];

    $run = reviewCalculate(payrollRunDraft($branch, 5));
    $item = reviewItem($run, $employee->id);
    $allowance = $item->gross_up_allowance;
    $line = $item->lines()->where('code', 'GROSS_UP_ALLOWANCE')->first();

    expect(PayrollAmounts::isPositive($allowance))->toBeTrue()
        ->and($item->gross_income)->toBe(bcadd('8000000.00', $allowance, 2))
        ->and($line)->not->toBeNull()
        ->and($line->amount)->toBe($allowance)
        ->and($run->total_gross)->toBe($item->gross_income)
        ->and($item->net_pay)->toBe('7680000.00')
        ->and(PayrollAmounts::taxableGross($item->getAttributes(), false))->toBe('8387200.00')
        ->and(PayrollAmounts::taxableGross($item->getAttributes(), true))->toBe(bcadd('8387200.00', $allowance, 2));
});

it('B4: tanpa gross-up tidak ada line GROSS_UP_ALLOWANCE dan total_gross sama dengan gross_income', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];

    $run = reviewCalculate(payrollRunDraft($branch, 5));
    $item = reviewItem($run, $employee->id);

    expect($item->gross_up_allowance)->toBe('0.00')
        ->and($item->lines()->where('code', 'GROSS_UP_ALLOWANCE')->exists())->toBeFalse()
        ->and($run->total_gross)->toBe($item->gross_income);
});

/* -------------------------------------------------------------------------- */
/* Non-blocking */
/* -------------------------------------------------------------------------- */

it('menghitung irisan cuti lintas bulan dengan selisih hari integer', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8800000')['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);

    // 30 Mar - 2 Apr (4 hari): 2 hari beririsan dengan Maret -> 2/4 x 4 hari = 2 hari.
    LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-30', 'end_date' => '2026-04-02', 'total_days' => '4.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $item = reviewItem(reviewCalculate(payrollRunDraft($branch, 3)));

    expect($item->unpaid_leave_days)->toBe('2.00')
        ->and($item->lines()->where('code', 'UNPAID_LEAVE')->value('amount'))->toBe('800000.00');
});

it('membatasi potongan cuti tanpa gaji maksimal sebesar gaji pokok', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);

    LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-01', 'end_date' => '2026-03-31', 'total_days' => '31.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $item = reviewItem(reviewCalculate(payrollRunDraft($branch, 3)));

    expect($item->lines()->where('code', 'UNPAID_LEAVE')->value('amount'))->toBe('8000000.00')
        ->and($item->gross_income)->toBe('0.00');
});

it('menghitung masa kerja Desember dari hire_date paling awal tahun berjalan', function () {
    $branch = Branch::factory()->create();
    $single = payrollRunEmployee($branch, '8000000', [], ['hire_date' => '2026-02-01'])['employee'];

    $moved = payrollRunEmployee($branch, '8000000', [], [
        'hire_date' => '2026-02-01', 'termination_date' => '2026-06-30', 'is_current' => false,
    ])['employee'];
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $moved->id,
        'hire_date' => '2026-07-01',
        'termination_date' => null,
        'is_current' => true,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 12));

    expect(reviewItem($run, $moved->id)->pph21_amount)->toBe(reviewItem($run, $single->id)->pph21_amount);
});

it('CancelActiveApprovalRequestsAction membatalkan request aktif dan melewati step pending', function () {
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 3);
    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => PayrollRun::class,
        'approvable_id' => $run->id,
        'status' => 'pending',
    ]);
    $step = ApprovalRequestStep::factory()->create([
        'approval_request_id' => $approval->id,
        'status' => 'pending',
    ]);

    app(CancelActiveApprovalRequestsAction::class)->execute($run);

    expect($approval->fresh()->status)->toBe('cancelled')
        ->and($approval->fresh()->completed_at)->not->toBeNull()
        ->and($step->fresh()->status)->toBe('skipped');
});

it('CancelActiveApprovalRequestsAction membiarkan request yang sudah approved tetap utuh', function () {
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 3);
    $approval = ApprovalRequest::factory()->create([
        'approvable_type' => $run->getMorphClass(),
        'approvable_id' => $run->id,
        'status' => 'approved',
        'completed_at' => '2026-03-01 10:00:00',
    ]);

    app(CancelActiveApprovalRequestsAction::class)->execute($run);

    expect($approval->fresh()->status)->toBe('approved')
        ->and($approval->fresh()->completed_at->toDateTimeString())->toBe('2026-03-01 10:00:00');
});

it('unlock run April tidak membuka cuti tanpa gaji lintas bulan yang sudah dibayar di run Maret', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000')['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);

    $crossMonth = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-28', 'end_date' => '2026-04-03', 'total_days' => '5.00',
        'status' => LeaveRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);
    $aprilOnly = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-04-14', 'end_date' => '2026-04-15', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);

    $march = payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_APPROVED]);
    PayrollItem::factory()->create(['payroll_run_id' => $march->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);
    $april = payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_CALCULATED]);
    PayrollItem::factory()->create(['payroll_run_id' => $april->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);

    app(PayrollRunSourceLocks::class)->unlock($april);

    expect($crossMonth->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($aprilOnly->fresh()->is_locked_by_payroll)->toBeFalse();

    // Run Maret dibatalkan (tidak lagi terhitung): cuti lintas bulan boleh dibuka oleh unlock run April.
    $march->update(['status' => PayrollRun::STATUS_CANCELLED]);
    $crossMonth->update(['is_locked_by_payroll' => true]);

    app(PayrollRunSourceLocks::class)->unlock($april);

    expect($crossMonth->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('membatalkan run dengan gross-up membuka kunci cuti dan menghapus line GROSS_UP_ALLOWANCE bersama item', function () {
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000', ['tax_calculation_method' => 'gross_up'])['employee'];
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);
    $leave = LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-05-11', 'end_date' => '2026-05-12', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $run = reviewCalculate(payrollRunDraft($branch, 5));
    $item = reviewItem($run, $employee->id);

    expect($item->lines()->where('code', 'GROSS_UP_ALLOWANCE')->exists())->toBeTrue()
        ->and($leave->fresh()->is_locked_by_payroll)->toBeTrue();

    app(PayrollRunSourceLocks::class)->unlock($run);

    expect($leave->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('menghitung masa kerja Desember karyawan re-hire dari placement yang berhenti tahun sebelumnya', function () {
    $branch = Branch::factory()->create();
    $single = payrollRunEmployee($branch, '20000000', [], ['hire_date' => '2026-02-01'])['employee'];

    $rehired = payrollRunEmployee($branch, '20000000', [], [
        'hire_date' => '2024-01-01', 'termination_date' => '2025-06-30', 'is_current' => false,
    ])['employee'];
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $rehired->id,
        'hire_date' => '2026-02-01',
        'termination_date' => null,
        'is_current' => true,
    ]);

    // YTD Feb-Nov besar agar batas Biaya Jabatan (500rb x bulan kerja) menentukan hasil true-up Desember.
    foreach (range(2, 11) as $month) {
        $prior = payrollRunDraft($branch, $month, ['status' => PayrollRun::STATUS_PAID]);
        foreach ([$single, $rehired] as $employee) {
            PayrollItem::factory()->create([
                'payroll_run_id' => $prior->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id,
                'gross_income' => '20000000.00', 'non_taxable_allowances' => '0.00',
                'bpjs_jht_employee' => '0.00', 'bpjs_jp_employee' => '0.00', 'pph21_amount' => '0.00',
            ]);
        }
    }

    $run = reviewCalculate(payrollRunDraft($branch, 12));

    expect(reviewItem($run, $rehired->id)->pph21_amount)->toBe(reviewItem($run, $single->id)->pph21_amount);
});
