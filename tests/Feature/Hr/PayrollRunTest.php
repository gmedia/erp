<?php

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

const PAYROLL_ADMIN_PERMISSIONS = [
    'hr_payroll', 'hr_payroll.create', 'hr_payroll.edit', 'hr_payroll.delete',
    'hr_payroll.calculate', 'hr_payroll.submit', 'hr_payroll.export_bank',
];

beforeEach(function () {
    payrollRunSeedReferenceData();
});

/**
 * Admin payroll tanpa penempatan (tidak terikat cabang).
 *
 * @param  list<string>  $extra
 */
function payrollAdmin(array $extra = []): void
{
    Sanctum::actingAs(payrollRunActor([...PAYROLL_ADMIN_PERMISSIONS, ...$extra]), ['*']);
}

function calculateRun(PayrollRun $run): PayrollRun
{
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertOk();

    return $run->fresh();
}

/* -------------------------------------------------------------------------- */
/* CRUD & validasi */
/* -------------------------------------------------------------------------- */

it('membuat payroll run draft dengan nomor PAY dan ulid', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();

    $response = postJson('/api/payroll-runs', [
        'branch_id' => $branch->id,
        'period_year' => 2026,
        'period_month' => 3,
        'run_type' => 'regular',
        'notes' => 'Gaji Maret',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.company_id', $branch->company_id);

    expect($response->json('data.document_number'))->toStartWith('PAY-')
        ->and(strlen($response->json('data.ulid')))->toBe(26);
});

it('menolak payroll run duplikat untuk cabang, periode, dan jenis yang sama', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $payload = ['branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 4, 'run_type' => 'regular'];

    postJson('/api/payroll-runs', $payload)->assertCreated();
    postJson('/api/payroll-runs', $payload)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_run_duplicate');

    postJson('/api/payroll-runs', [...$payload, 'run_type' => 'bonus'])->assertCreated();
});

it('menolak input malformed dengan 422 (bukan 500)', function (array $override) {
    payrollAdmin();
    $branch = Branch::factory()->create();

    postJson('/api/payroll-runs', array_merge([
        'branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 5, 'run_type' => 'regular',
    ], $override))->assertStatus(422);
})->with([
    'branch boolean' => [['branch_id' => true]],
    'branch array' => [['branch_id' => [1]]],
    'branch nested array' => [['branch_id' => [[1]]]],
    'branch notasi ilmiah' => [['branch_id' => '1e1']],
    'branch tidak ada' => [['branch_id' => 999999]],
    'company boolean' => [['company_id' => true]],
    'company array' => [['company_id' => ['a']]],
    'tahun boolean' => [['period_year' => true]],
    'tahun di luar rentang' => [['period_year' => 1999]],
    'bulan 13' => [['period_month' => 13]],
    'bulan 0' => [['period_month' => 0]],
    'bulan array' => [['period_month' => [5]]],
    'run_type array' => [['run_type' => ['regular']]],
    'run_type asing' => [['run_type' => 'severance']],
    'notes array' => [['notes' => ['x']]],
]);

it('selalu mencap company_id dari perusahaan aktif dan menolak company_id perusahaan lain', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $company = Company::factory()->create();

    postJson('/api/payroll-runs', [
        'branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 6,
        'run_type' => 'regular', 'company_id' => null,
    ])->assertCreated()->assertJsonPath('data.company_id', $branch->company_id);

    postJson('/api/payroll-runs', [
        'branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 7,
        'run_type' => 'regular', 'company_id' => $branch->company_id,
    ])->assertCreated()->assertJsonPath('data.company_id', $branch->company_id);

    postJson('/api/payroll-runs', [
        'branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 8,
        'run_type' => 'regular', 'company_id' => $company->id,
    ])->assertForbidden();
});

it('menampilkan, memfilter, mengubah catatan, dan menghapus draft', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 2);
    payrollRunDraft($branch, 3, ['status' => PayrollRun::STATUS_CANCELLED]);

    getJson("/api/payroll-runs/{$run->ulid}")->assertOk()->assertJsonPath('data.ulid', $run->ulid);
    getJson("/api/payroll-runs?branch_id={$branch->id}&status=draft")->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/payroll-runs?period_month=3&period_year=2026&run_type=regular')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/payroll-runs?status[]=draft&branch_id=1e1')->assertOk();

    putJson("/api/payroll-runs/{$run->ulid}", [])->assertStatus(422);
    putJson("/api/payroll-runs/{$run->ulid}", ['notes' => ['x']])->assertStatus(422);
    putJson("/api/payroll-runs/{$run->ulid}", ['notes' => 'Revisi'])->assertOk()->assertJsonPath('data.notes', 'Revisi');
    putJson("/api/payroll-runs/{$run->ulid}", ['notes' => null])->assertOk()->assertJsonPath('data.notes', null);

    deleteJson("/api/payroll-runs/{$run->ulid}")->assertNoContent();
    expect(PayrollRun::query()->whereKey($run->id)->exists())->toBeFalse();
});

it('menolak ubah dan hapus pada run yang bukan draft', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $approved = payrollRunDraft($branch, 8, ['status' => PayrollRun::STATUS_APPROVED]);

    putJson("/api/payroll-runs/{$approved->ulid}", ['notes' => 'x'])
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
    deleteJson("/api/payroll-runs/{$approved->ulid}")
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
});

it('menolak aksi tanpa izin granular', function () {
    Sanctum::actingAs(payrollRunActor(['hr_payroll']), ['*']);
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch);

    postJson('/api/payroll-runs', ['branch_id' => $branch->id])->assertForbidden();
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertForbidden();
    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertForbidden();
    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertForbidden();
    deleteJson("/api/payroll-runs/{$run->ulid}")->assertForbidden();
    getJson("/api/payroll-runs/{$run->ulid}/bank-transfer-csv")->assertForbidden();
    getJson("/api/payroll-runs/{$run->ulid}")->assertOk();
});

it('mengembalikan 404 untuk ulid yang tidak valid', function () {
    payrollAdmin();

    getJson('/api/payroll-runs/bukan-ulid')->assertNotFound();
    postJson('/api/payroll-runs/bukan-ulid/calculate')->assertNotFound();
});

/* -------------------------------------------------------------------------- */
/* Isolasi cabang */
/* -------------------------------------------------------------------------- */

it('mengisolasi cabang: 404 sebelum validasi dan tidak ada oracle lintas cabang', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    Sanctum::actingAs(payrollRunActor([...PAYROLL_ADMIN_PERMISSIONS], $own), ['*']);

    $foreign = payrollRunDraft($other, 3);
    $mine = payrollRunDraft($own, 3);

    // Cabang lain + payload cacat tetap 404 (bukan 422).
    postJson('/api/payroll-runs', ['branch_id' => $other->id, 'period_month' => 99])->assertNotFound();
    postJson('/api/payroll-runs', ['branch_id' => $other->id, 'period_year' => 2026, 'period_month' => 9, 'run_type' => 'regular'])->assertNotFound();
    postJson('/api/payroll-runs', ['branch_id' => true])->assertNotFound();

    getJson("/api/payroll-runs/{$foreign->ulid}")->assertNotFound();
    putJson("/api/payroll-runs/{$foreign->ulid}", ['notes' => 'x'])->assertNotFound();
    deleteJson("/api/payroll-runs/{$foreign->ulid}")->assertNotFound();
    postJson("/api/payroll-runs/{$foreign->ulid}/calculate")->assertNotFound();
    postJson("/api/payroll-runs/{$foreign->ulid}/submit")->assertNotFound();
    postJson("/api/payroll-runs/{$foreign->ulid}/cancel")->assertNotFound();
    getJson("/api/payroll-runs/{$foreign->ulid}/items")->assertNotFound();
    getJson("/api/payroll-runs/{$foreign->ulid}/bank-transfer-csv")->assertNotFound();

    $ids = collect(getJson("/api/payroll-runs?branch_id={$other->id}")->assertOk()->json('data'))->pluck('id');
    expect($ids->all())->toBe([$mine->id]);
});

/* -------------------------------------------------------------------------- */
/* Kalkulasi Jan-Nov (TER) */
/* -------------------------------------------------------------------------- */

it('menghitung item bulanan TER dengan BPJS, snapshot masked, dan total run', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000');
    $run = calculateRun(payrollRunDraft($branch, 3));

    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    expect($run->status)->toBe('calculated')
        ->and($run->employee_count)->toBe(1)
        ->and($run->calculated_at)->not->toBeNull()
        ->and($item->base_salary)->toBe('8000000.00')
        ->and($item->gross_income)->toBe('8000000.00')
        ->and($item->bpjs_jkk_employer)->toBe('43200.00')
        ->and($item->bpjs_jkm_employer)->toBe('24000.00')
        ->and($item->bpjs_jkn_employer)->toBe('320000.00')
        ->and($item->bpjs_jht_employer)->toBe('296000.00')
        ->and($item->bpjs_jp_employer)->toBe('160000.00')
        ->and($item->bpjs_jkn_employee)->toBe('80000.00')
        ->and($item->bpjs_jht_employee)->toBe('160000.00')
        ->and($item->bpjs_jp_employee)->toBe('80000.00')
        // Objek pajak = 8.000.000 + JKK + JKM + JKN pemberi kerja = 8.387.200; TER A 1,5%.
        ->and($item->pph21_amount)->toBe('125808.00')
        ->and($item->net_pay)->toBe('7554192.00')
        ->and($item->ptkp_status)->toBe('TK/0')
        ->and($item->ter_category)->toBe('A')
        ->and($item->nik_masked)->toBe('************8901')
        ->and($item->npwp_masked)->toBe('************2345')
        ->and($item->bank_account_last4)->toBe('7890')
        ->and($run->total_gross)->toBe('8000000.00')
        ->and($run->total_tax_pph21)->toBe('125808.00')
        ->and($run->total_bpjs_employer)->toBe('843200.00')
        ->and($run->total_bpjs_employee)->toBe('320000.00')
        ->and($run->total_net_pay)->toBe('7554192.00');

    expect($item->lines()->where('category', 'tax')->value('amount'))->toBe('125808.00')
        ->and($item->lines()->where('code', 'BASIC_SALARY')->exists())->toBeTrue();
});

it('menghitung tunjangan pajak, non-pajak, dan potongan manual', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '6000000');
    payrollRunSalary($emp['employee'], 'POSITION_ALLOWANCE', '1000000');
    payrollRunSalary($emp['employee'], 'MEAL_ALLOWANCE', '500000');
    payrollRunSalary($emp['employee'], 'LOAN_DEDUCTION', '250000');

    $run = calculateRun(payrollRunDraft($branch, 4));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    expect($item->base_salary)->toBe('6000000.00')
        ->and($item->taxable_allowances)->toBe('1000000.00')
        ->and($item->non_taxable_allowances)->toBe('500000.00')
        ->and($item->gross_income)->toBe('7500000.00')
        ->and($item->other_deductions)->toBe('250000.00')
        // Upah BPJS = gaji pokok + tunjangan jabatan (7.000.000); tunjangan makan tidak masuk.
        ->and($item->bpjs_jkn_employee)->toBe('70000.00');
});

it('menghitung gross-up: PPh ditanggung perusahaan sehingga net pay = bruto - iuran karyawan', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000', ['tax_calculation_method' => 'gross_up']);

    $run = calculateRun(payrollRunDraft($branch, 5));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    expect(bccomp($item->gross_up_allowance, '0', 2))->toBe(1)
        ->and($item->gross_up_allowance)->toBe($item->pph21_amount)
        ->and($item->net_pay)->toBe('7680000.00')
        ->and($run->total_gross)->toBe(bcadd('8000000.00', $item->gross_up_allowance, 2));
});

it('menghitung THR sebagai selisih TER tanpa BPJS dan tanpa gaji pokok', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    payrollRunSalary($emp['employee'], 'THR', '8000000');

    $run = calculateRun(payrollRunDraft($branch, 3, ['run_type' => PayrollRun::TYPE_THR]));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    expect($item->thr_bonus_amount)->toBe('8000000.00')
        ->and($item->base_salary)->toBe('0.00')
        ->and($item->bpjs_jkn_employee)->toBe('0.00')
        ->and($item->pph21_amount)->toBe('120000.00')
        ->and($item->net_pay)->toBe('7880000.00');
});

it('menghitung bonus sebagai selisih TER atas run reguler bulan yang sama', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    payrollRunSalary($emp['employee'], 'BONUS', '2000000');

    $regular = calculateRun(payrollRunDraft($branch, 6));
    $bonus = calculateRun(payrollRunDraft($branch, 6, ['run_type' => PayrollRun::TYPE_BONUS]));

    $regularItem = PayrollItem::query()->where('payroll_run_id', $regular->id)->firstOrFail();
    $bonusItem = PayrollItem::query()->where('payroll_run_id', $bonus->id)->firstOrFail();

    // TER(8.387.200 + 2.000.000 = 10.387.200 -> 2,50%) - TER(8.387.200 -> 1,50%).
    expect($bonusItem->pph21_amount)->toBe('133872.00')
        ->and($bonusItem->net_pay)->toBe('1866128.00')
        ->and($regularItem->pph21_amount)->toBe('125808.00');
});

it('menolak perhitungan bila karyawan tidak punya profil HR dan tidak meninggalkan kunci', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $employee = payrollRunEmployee($branch, '8000000');
    EmployeeHrProfile::query()->where('employee_id', $employee['employee']->id)->delete();
    AttendanceRecord::factory()->create([
        'employee_id' => $employee['employee']->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-02',
    ]);
    $run = payrollRunDraft($branch, 3);

    postJson("/api/payroll-runs/{$run->ulid}/calculate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_profile_missing');

    expect($run->fresh()->status)->toBe('draft')
        ->and(PayrollItem::query()->count())->toBe(0)
        ->and(AttendanceRecord::query()->where('is_locked_by_payroll', true)->count())->toBe(0);
});

it('menolak hitung pada status yang tidak diizinkan', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();

    foreach (['pending_approval', 'approved', 'cancelled', 'paid'] as $index => $status) {
        $run = payrollRunDraft($branch, $index + 1, ['status' => $status]);

        postJson("/api/payroll-runs/{$run->ulid}/calculate")
            ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
    }
});

/* -------------------------------------------------------------------------- */
/* Lembur, cuti, absensi, dan kunci payroll */
/* -------------------------------------------------------------------------- */

it('menghitung lembur disetujui, cuti tanpa gaji, dan absen lalu mengunci sumbernya', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    $employee = $emp['employee'];

    $approved = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED, 'multiplier_hours' => '5.50', 'hourly_divisor_snapshot' => 173,
        'duration_minutes' => 180,
    ]);
    $draft = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-11',
        'status' => OvertimeRequest::STATUS_DRAFT,
    ]);
    $absent = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-12',
        'status' => AttendanceRecord::STATUS_ABSENT,
    ]);
    $present = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-13',
    ]);
    $outsidePeriod = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-04-01',
    ]);
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);
    $paid = LeaveType::factory()->create(['is_paid' => true]);
    LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-16', 'end_date' => '2026-03-17', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);
    LeaveRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'leave_type_id' => $paid->id,
        'start_date' => '2026-03-18', 'end_date' => '2026-03-19', 'total_days' => '2.00',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    $run = calculateRun(payrollRunDraft($branch, 3));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    // 5,50 x 8.000.000 / 173 = 254.335,26; hari tanpa gaji = 2 cuti + 1 absen = 3 hari.
    expect($item->overtime_amount)->toBe('254335.26')
        ->and($item->overtime_hours)->toBe('3.00')
        ->and($item->unpaid_leave_days)->toBe('3.00')
        ->and($item->gross_income)->toBe(bcsub('8254335.26', bcdiv('24000000', '22', 2), 2))
        ->and($approved->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($draft->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($absent->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($present->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($outsidePeriod->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('hitung ulang membuka kunci lama, menghapus item lama, dan memasukkan data baru', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    $employee = $emp['employee'];
    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED,
    ]);
    $run = calculateRun(payrollRunDraft($branch, 3));
    $firstItemId = PayrollItem::query()->where('payroll_run_id', $run->id)->value('id');

    // Lembur yang sudah terkunci run ini tetap ikut saat hitung ulang; lembur baru ikut juga.
    $second = OvertimeRequest::factory()->create([
        'employee_id' => $employee->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-20',
        'status' => OvertimeRequest::STATUS_APPROVED, 'duration_minutes' => 60,
    ]);
    calculateRun($run);

    $items = PayrollItem::query()->where('payroll_run_id', $run->id)->get();
    expect($items)->toHaveCount(1)
        ->and($items->first()->id)->not->toBe($firstItemId)
        ->and($items->first()->overtime_hours)->toBe('4.00')
        ->and($overtime->fresh()->is_locked_by_payroll)->toBeTrue()
        ->and($second->fresh()->is_locked_by_payroll)->toBeTrue();
});

it('membatalkan run membuka kunci absensi dan lembur', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $emp['employee']->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED,
    ]);
    $attendance = AttendanceRecord::factory()->create([
        'employee_id' => $emp['employee']->id, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-10',
    ]);
    $run = calculateRun(payrollRunDraft($branch, 3));
    expect($overtime->fresh()->is_locked_by_payroll)->toBeTrue();

    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($overtime->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($attendance->fresh()->is_locked_by_payroll)->toBeFalse();

    postJson("/api/payroll-runs/{$run->ulid}/cancel")
        ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
    postJson("/api/payroll-runs/{$run->ulid}/calculate")->assertStatus(422);
});

it('run non-regular tidak mengunci absensi dan lembur', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    payrollRunSalary($emp['employee'], 'BONUS', '1000000');
    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $emp['employee']->id, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-10',
        'status' => OvertimeRequest::STATUS_APPROVED,
    ]);

    calculateRun(payrollRunDraft($branch, 3, ['run_type' => PayrollRun::TYPE_BONUS]));

    expect($overtime->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('run off-cycle hanya memuat komponen manual non-THR/bonus', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');
    payrollRunSalary($emp['employee'], 'LATE_DEDUCTION', '100000');
    payrollRunSalary($emp['employee'], 'THR', '5000000');

    $run = calculateRun(payrollRunDraft($branch, 3, ['run_type' => PayrollRun::TYPE_OFF_CYCLE]));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    expect($item->base_salary)->toBe('0.00')
        ->and($item->thr_bonus_amount)->toBe('0.00')
        ->and($item->other_deductions)->toBe('100000.00');
});

/* -------------------------------------------------------------------------- */
/* Desember Pasal 17 & terminasi */
/* -------------------------------------------------------------------------- */

it('Desember memakai true-up Pasal 17 dari YTD run sebelumnya (kurang potong)', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');

    foreach (range(1, 11) as $month) {
        payrollRunPriorItem($branch, $emp['employee'], $month);
    }

    $run = calculateRun(payrollRunDraft($branch, 12));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    // 12 x 8.387.200 = 100.646.400; biaya jabatan 5.032.320; JHT+JP 2.880.000; PTKP 54.000.000;
    // PKP 38.734.000 -> pajak tahunan 5% = 1.936.700; dikurangi 11 x 125.808 = 552.812.
    expect($item->pph21_amount)->toBe('552812.00')
        ->and($item->net_pay)->toBe(bcsub('7680000.00', '552812.00', 2));
});

it('Desember lebih bayar menghasilkan PPh 21 negatif yang menambah net pay', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');

    foreach (range(1, 11) as $month) {
        payrollRunPriorItem($branch, $emp['employee'], $month, ['pph21_amount' => '300000.00']);
    }

    $run = calculateRun(payrollRunDraft($branch, 12));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    // 1.936.700 - 11 x 300.000 = -1.363.300 (lebih bayar dikembalikan).
    expect($item->pph21_amount)->toBe('-1363300.00')
        ->and($item->net_pay)->toBe('9043300.00')
        ->and($run->total_tax_pph21)->toBe('-1363300.00');
});

it('Desember mengabaikan run berstatus draft, cancelled, dan rejected pada YTD', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000');

    foreach (range(1, 11) as $month) {
        $item = payrollRunPriorItem($branch, $emp['employee'], $month);
        $item->run()->update(['status' => $month % 2 === 0 ? 'cancelled' : 'rejected']);
    }

    $run = calculateRun(payrollRunDraft($branch, 12));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    // Hanya bulan Desember yang terhitung: 1 bulan, tanpa pajak terbayar.
    expect(bccomp($item->pph21_amount, '0', 2))->toBe(0);
});

it('terminasi di tengah tahun memakai Pasal 17 dan menghasilkan lebih bayar', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    $emp = payrollRunEmployee($branch, '8000000', [], [
        'termination_date' => '2026-06-15', 'is_current' => false,
    ]);

    foreach (range(1, 5) as $month) {
        payrollRunPriorItem($branch, $emp['employee'], $month);
    }

    $run = calculateRun(payrollRunDraft($branch, 6));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    // 6 bulan x 8.387.200 di bawah PTKP -> pajak tahunan 0; dikurangi 5 x 125.808 = -629.040.
    expect($item->pph21_amount)->toBe('-629040.00')
        ->and($item->net_pay)->toBe(bcsub('7680000.00', '-629040.00', 2));
});

it('karyawan yang berhenti sebelum periode tidak ikut run', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000', [], ['termination_date' => '2026-04-30', 'is_current' => false]);
    payrollRunEmployee($branch, '8000000', [], ['termination_date' => '2026-04-30', 'is_current' => true]);
    payrollRunEmployee($branch, '8000000', [], ['hire_date' => '2026-07-01']);
    payrollRunEmployee($branch, '8000000');

    $run = calculateRun(payrollRunDraft($branch, 6));

    expect($run->employee_count)->toBe(1);
});

/* -------------------------------------------------------------------------- */
/* Slip gaji, masking, dan audit */
/* -------------------------------------------------------------------------- */

it('slip gaji dan daftar item masked tanpa view_sensitive, penuh dengan view_sensitive', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000');
    $run = calculateRun(payrollRunDraft($branch, 3));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();

    $masked = getJson("/api/payroll-runs/{$run->ulid}/items/{$item->ulid}/payslip")->assertOk();
    expect($masked->json('data.nik'))->toBe('************8901')
        ->and($masked->json('data.npwp'))->toBe('************2345')
        ->and($masked->json('data.bank_account_number'))->toBe('******7890')
        ->and($masked->json('data.net_pay'))->toBe('7554192.00')
        ->and($masked->json('data.lines'))->not->toBeEmpty()
        ->and($masked->getContent())->not->toContain('3174012345678901')
        ->and($masked->getContent())->not->toContain('1234567890');

    $list = getJson("/api/payroll-runs/{$run->ulid}/items")->assertOk();
    expect($list->json('data.0.bank_account_number'))->toBe('******7890')
        ->and($list->getContent())->not->toContain('1234567890');

    payrollAdmin(['hr_payroll.view_sensitive']);
    $full = getJson("/api/payroll-runs/{$run->ulid}/items/{$item->ulid}/payslip")->assertOk();
    expect($full->json('data.nik'))->toBe('3174012345678901')
        ->and($full->json('data.npwp'))->toBe('0123456789012345')
        ->and($full->json('data.bank_account_number'))->toBe('1234567890');

    $fullList = getJson("/api/payroll-runs/{$run->ulid}/items")->assertOk();
    expect($fullList->json('data.0.bank_account_number'))->toBe('1234567890');
});

it('slip gaji dari run lain menghasilkan 404', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000');
    $runA = calculateRun(payrollRunDraft($branch, 3));
    $runB = payrollRunDraft($branch, 4);
    $item = PayrollItem::query()->where('payroll_run_id', $runA->id)->firstOrFail();

    getJson("/api/payroll-runs/{$runB->ulid}/items/{$item->ulid}/payslip")->assertNotFound();
});

it('tidak mencatat gaji, pajak, NIK, NPWP, dan rekening ke activity_log', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    payrollRunEmployee($branch, '8000000');
    $run = calculateRun(payrollRunDraft($branch, 3));
    $item = PayrollItem::query()->where('payroll_run_id', $run->id)->firstOrFail();
    $item->update(['net_pay' => '1234567.89', 'bank_account_last4' => '4321']);

    $logs = DB::table('activity_log')->where('subject_type', PayrollItem::class)->get();
    expect($logs)->not->toBeEmpty();

    $blob = $logs->pluck('properties')->implode(' ');
    foreach ([...PayrollItem::MONEY_FIELDS, ...PayrollItem::IDENTITY_FIELDS, 'unpaid_leave_days', 'overtime_hours'] as $field) {
        expect($blob)->not->toContain('"' . $field . '"');
    }

    expect($blob)->not->toContain('7554192')
        ->and($blob)->not->toContain('1234567.89')
        ->and($blob)->not->toContain('8901')
        ->and($blob)->not->toContain('4321');
});

/* -------------------------------------------------------------------------- */
/* CSV transfer bank */
/* -------------------------------------------------------------------------- */

it('CSV transfer bank hanya untuk run approved/posted/paid', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();

    foreach (['draft', 'calculated', 'pending_approval', 'rejected', 'cancelled'] as $index => $status) {
        $run = payrollRunDraft($branch, $index + 1, ['status' => $status]);

        getJson("/api/payroll-runs/{$run->ulid}/bank-transfer-csv")
            ->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_not_payable');
    }

    foreach (['approved', 'posted', 'paid'] as $index => $status) {
        $run = payrollRunDraft($branch, $index + 6, ['status' => $status]);

        getJson("/api/payroll-runs/{$run->ulid}/bank-transfer-csv")->assertOk();
    }
});

it('CSV transfer bank menetralkan formula, menyamarkan rekening, dan melewati net_pay nol', function () {
    payrollAdmin();
    $branch = Branch::factory()->create();
    foreach (['=HYPERLINK("http://x")', '+SUM(1)', '-2+3', '@cmd', "\tTab"] as $payload) {
        payrollRunEmployee($branch, '8000000', ['bank_account_holder' => $payload, 'bank_name' => $payload]);
    }
    $zero = payrollRunEmployee($branch, '8000000');
    $run = calculateRun(payrollRunDraft($branch, 3));
    PayrollItem::query()->where('employee_id', $zero['employee']->id)->update(['net_pay' => '0.00']);
    $run->update(['status' => PayrollRun::STATUS_APPROVED]);

    $response = getJson("/api/payroll-runs/{$run->ulid}/bank-transfer-csv")->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv');

    $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $response->getContent()))));
    $header = array_shift($rows);
    $holders = array_column($rows, array_search('account_holder', $header, true));

    expect($rows)->toHaveCount(5)
        ->and($holders)->toContain("'=HYPERLINK(\"http://x\")", "'+SUM(1)", "'-2+3", "'@cmd", "'\tTab")
        ->and(array_unique(array_column($rows, array_search('account_number', $header, true))))->toBe(['******7890'])
        ->and(array_unique(array_column($rows, array_search('amount', $header, true))))->not->toContain('0.00')
        ->and($response->getContent())->not->toContain('1234567890');

    payrollAdmin(['hr_payroll.view_sensitive']);
    $full = getJson("/api/payroll-runs/{$run->ulid}/bank-transfer-csv")->assertOk();
    expect($full->getContent())->toContain('1234567890');
});

/* -------------------------------------------------------------------------- */
/* Model */
/* -------------------------------------------------------------------------- */

it('model memakai ulid sebagai route key dan factory item valid', function () {
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch);
    $item = PayrollItem::factory()->create(['payroll_run_id' => $run->id, 'branch_id' => $branch->id]);

    expect($run->getRouteKeyName())->toBe('ulid')
        ->and($item->getRouteKeyName())->toBe('ulid')
        ->and($run->items)->toHaveCount(1)
        ->and($item->run->is($run))->toBeTrue()
        ->and($item->branch->is($branch))->toBeTrue()
        ->and($item->employee)->not->toBeNull()
        ->and(Employment::query()->count())->toBe(0);
});
