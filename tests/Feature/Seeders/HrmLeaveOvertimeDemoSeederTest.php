<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\User;
use Database\Seeders\HrmLeaveOvertimeDemoSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\OvertimeRateConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('hr');

function seedHrmDemoPrerequisites(): void
{
    seed(LeaveTypeSeeder::class);
    seed(OvertimeRateConfigSeeder::class);

    $year = (int) now()->year;
    FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);

    $branch = Branch::factory()->create(['name' => 'Kantor Pusat']);

    foreach (['EMP-000001', 'EMP-000003', 'EMP-000004', 'EMP-000005'] as $code) {
        $employee = Employee::factory()->create([
            'employee_id' => $code,
            'user_id' => User::factory()->create()->id,
        ]);
        Employment::factory()->withBranch($branch->id)->create([
            'employee_id' => $employee->id,
            'is_current' => true,
            'termination_date' => null,
        ]);
    }
}

it('menyemai cuti dan lembur di semua tahap secara idempoten', function () {
    seedHrmDemoPrerequisites();

    seed(HrmLeaveOvertimeDemoSeeder::class);
    seed(HrmLeaveOvertimeDemoSeeder::class);

    $stages = ['approved', 'cancelled', 'draft', 'pending_approval', 'rejected'];

    expect(LeaveRequest::query()->count())->toBe(7)
        ->and(LeaveRequest::query()->pluck('status')->unique()->sort()->values()->all())->toBe($stages)
        ->and(OvertimeRequest::query()->count())->toBe(5)
        ->and(OvertimeRequest::query()->pluck('status')->sort()->values()->all())->toBe($stages)
        ->and(EmployeeLeaveBalance::query()->count())->toBe(12)
        ->and(LeaveRequest::query()->pluck('ulid')->every(fn ($ulid) => strlen((string) $ulid) === 26))->toBeTrue();
});

it('saldo cuti konsisten dengan pengajuan approved dan pending', function () {
    seedHrmDemoPrerequisites();

    seed(HrmLeaveOvertimeDemoSeeder::class);

    foreach (EmployeeLeaveBalance::query()->get() as $balance) {
        $requests = LeaveRequest::query()
            ->where('employee_id', $balance->employee_id)
            ->where('leave_type_id', $balance->leave_type_id);
        $used = '0.00';
        $pending = '0.00';

        foreach ($requests->get() as $request) {
            if ($request->status === 'approved') {
                $used = bcadd($used, (string) $request->total_days, 2);
            } elseif ($request->status === 'pending_approval') {
                $pending = bcadd($pending, (string) $request->total_days, 2);
            }
        }

        expect(bccomp($used, (string) $balance->used_days, 2))->toBe(0)
            ->and(bccomp($pending, (string) $balance->pending_days, 2))->toBe(0);
    }
});

it('baris actionable dimiliki karyawan non-admin dan tanggalnya di tahun fiskal berjalan', function () {
    seedHrmDemoPrerequisites();

    seed(HrmLeaveOvertimeDemoSeeder::class);

    $year = (int) now()->year;

    foreach ([LeaveRequest::query()->get(), OvertimeRequest::query()->get()] as $rows) {
        foreach ($rows as $row) {
            expect($row->created_by)->toBe($row->employee->user_id)
                ->and((string) $row->employee->employee_id)->not->toBe('EMP-000002');
        }
    }

    expect(LeaveRequest::query()->whereYear('start_date', '!=', $year)->count())->toBe(0)
        ->and(OvertimeRequest::query()->whereYear('overtime_date', '!=', $year)->count())->toBe(0);
});

it('dilewati tanpa error saat prasyarat belum ada', function () {
    seed(HrmLeaveOvertimeDemoSeeder::class);

    expect(LeaveRequest::query()->count())->toBe(0);
});
