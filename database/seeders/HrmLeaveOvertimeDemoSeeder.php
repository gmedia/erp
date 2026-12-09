<?php

namespace Database\Seeders;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Hr\CreateLeaveRequestAction;
use App\Actions\Hr\GenerateOvertimeRequestNumberAction;
use App\Models\ApprovalFlow;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Services\Hr\OvertimeMultiplierCalculator;
use App\Support\Demo\DemoCalendar;
use Carbon\CarbonImmutable;
use Database\Seeders\Concerns\SeedsApprovalRequests;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data demo cuti dan lembur di semua tahap alur (draft, pending_approval, approved, rejected,
 * cancelled) pada tahun fiskal berjalan (#1162).
 *
 * - Pemohon dan pembuat baris draft/pending adalah karyawan non-admin, sehingga admin dapat
 *   menyetujui tanpa terhalang SoD. Baris cuti pending/approved tidak memakai EMP-000001 agar tidak
 *   bertabrakan dengan jendela tanggal pengujian E2E.
 * - Saldo cuti diturunkan dari seluruh pengajuan karyawan (pending/approved), jadi selalu konsisten.
 * - Idempoten: kunci cuti = (karyawan, jenis, tanggal mulai); lembur = (karyawan, tanggal, jam mulai).
 *   Nomor dokumen hanya diterbitkan saat baris baru dibuat. Tanggal lembur memakai tahun fiskal
 *   berjalan, tidak pernah tahun 2031 yang dipakai spec E2E lembur.
 *
 * Dijalankan SETELAH karyawan demo, `LeaveTypeSeeder`, `OvertimeRateConfigSeeder`, dan
 * `ApprovalFlowSampleDataSeeder`. Dilewati bila prasyarat belum ada.
 */
class HrmLeaveOvertimeDemoSeeder extends Seeder
{
    use SeedsApprovalRequests;

    private const BALANCE_TYPES = ['ANNUAL', 'MARRIAGE', 'SICK'];

    /** Saldo cuti sakit demo (jenis ini tidak punya jatah bawaan). */
    private const SICK_ENTITLEMENT = '12.00';

    /** Kode karyawan => saldo cuti tahunan yang dibawa dari tahun lalu. */
    private const CARRIED_OVER = [
        'EMP-000001' => '0.00',
        'EMP-000003' => '2.00',
        'EMP-000004' => '3.00',
        'EMP-000005' => '1.00',
    ];

    /**
     * Pengajuan cuti: [kode karyawan, jenis, bulan, hari mulai, hari selesai, setengah hari, status, alasan, penyetuju, alasan penolakan].
     *
     * @var list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: bool, 6: string, 7: string, 8: ?string, 9: ?string}>
     */
    private const LEAVES = [
        ['EMP-000001', 'ANNUAL', 7, 20, 21, false, LeaveRequest::STATUS_DRAFT, 'Mengurus keperluan keluarga di luar kota.', null, null],
        ['EMP-000003', 'ANNUAL', 3, 9, 10, false, LeaveRequest::STATUS_DRAFT, 'Menghadiri acara wisuda adik.', null, null],
        ['EMP-000004', 'ANNUAL', 4, 13, 15, false, LeaveRequest::STATUS_PENDING_APPROVAL, 'Liburan keluarga saat libur sekolah.', null, null],
        ['EMP-000005', 'ANNUAL', 2, 16, 18, false, LeaveRequest::STATUS_APPROVED, 'Pulang kampung menjenguk orang tua.', 'EMP-000004', null],
        ['EMP-000005', 'MARRIAGE', 8, 3, 5, false, LeaveRequest::STATUS_APPROVED, 'Pernikahan pribadi.', 'EMP-000003', null],
        ['EMP-000003', 'ANNUAL', 5, 4, 5, false, LeaveRequest::STATUS_REJECTED, 'Perjalanan pribadi.', 'EMP-000004', 'Bertepatan dengan persiapan audit tahunan.'],
        ['EMP-000004', 'ANNUAL', 6, 8, 8, true, LeaveRequest::STATUS_CANCELLED, 'Mengantar anak ke dokter.', null, null],
    ];

    /**
     * Pengajuan lembur: [kode karyawan, bulan, hari, jam mulai, jam selesai, status, alasan, penyetuju, alasan penolakan].
     *
     * @var list<array{0: string, 1: int, 2: int, 3: string, 4: string, 5: string, 6: string, 7: ?string, 8: ?string}>
     */
    private const OVERTIMES = [
        ['EMP-000001', 3, 11, '18:00', '20:00', OvertimeRequest::STATUS_DRAFT, 'Menyelesaikan laporan operasional bulanan.', null, null],
        ['EMP-000005', 4, 15, '18:00', '21:00', OvertimeRequest::STATUS_PENDING_APPROVAL, 'Migrasi data ke server baru di luar jam kerja.', null, null],
        ['EMP-000003', 2, 10, '17:00', '20:00', OvertimeRequest::STATUS_APPROVED, 'Rekonsiliasi data kehadiran akhir bulan.', 'EMP-000004', null],
        ['EMP-000004', 5, 12, '17:30', '19:30', OvertimeRequest::STATUS_REJECTED, 'Penyusunan dokumen anggaran tambahan.', 'EMP-000003', 'Anggaran lembur periode ini sudah habis.'],
        ['EMP-000005', 6, 17, '18:00', '20:30', OvertimeRequest::STATUS_CANCELLED, 'Pemeliharaan jaringan kantor.', null, null],
    ];

    public function run(): void
    {
        $year = $this->resolveYear();
        $employees = $this->employees();
        $types = LeaveType::query()->whereIn('code', self::BALANCE_TYPES)->get()->keyBy('code');

        if ($year === null || $employees->count() < count(self::CARRIED_OVER) || $types->count() < count(self::BALANCE_TYPES)) {
            return;
        }

        $this->seedLeaves($employees, $types, $year);
        $this->seedOvertimes($employees, $year);
        $this->seedBalances($employees, $types, $year);
    }

    private function resolveYear(): ?int
    {
        $name = DemoCalendar::currentFiscalYear()?->name;

        return $name !== null && ctype_digit((string) $name) ? (int) $name : null;
    }

    /**
     * @return Collection<string, Employee>
     */
    private function employees(): Collection
    {
        return Employee::query()
            ->whereIn('employee_id', array_keys(self::CARRIED_OVER))
            ->with('currentEmployment')
            ->get()
            ->filter(fn (Employee $employee): bool => $employee->currentEmployment?->branch_id !== null)
            ->keyBy('employee_id');
    }

    /**
     * Saldo = jatah + bawaan; terpakai/menunggu dihitung dari pengajuan yang ada (tanpa float).
     *
     * @param  Collection<string, Employee>  $employees
     * @param  Collection<string, LeaveType>  $types
     */
    private function seedBalances(Collection $employees, Collection $types, int $year): void
    {
        foreach ($employees as $code => $employee) {
            foreach ($types as $typeCode => $type) {
                [$used, $pending] = $this->consumedDays($employee->id, $type->id, $year);

                EmployeeLeaveBalance::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
                    [
                        'entitled_days' => $this->entitlement($type, $typeCode),
                        'carried_over_days' => $typeCode === 'ANNUAL' ? self::CARRIED_OVER[$code] : '0.00',
                        'used_days' => $used,
                        'pending_days' => $pending,
                    ],
                );
            }
        }
    }

    private function entitlement(LeaveType $type, string $typeCode): string
    {
        return $typeCode === 'SICK' ? self::SICK_ENTITLEMENT : bcadd((string) $type->default_days_per_year, '0', 2);
    }

    /**
     * @return array{0: string, 1: string} [terpakai, menunggu]
     */
    private function consumedDays(int $employeeId, int $leaveTypeId, int $year): array
    {
        $requests = LeaveRequest::query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->whereYear('start_date', $year)
            ->whereIn('status', [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_PENDING_APPROVAL])
            ->get(['status', 'total_days']);

        $used = '0.00';
        $pending = '0.00';

        foreach ($requests as $request) {
            $days = (string) $request->total_days;

            if ($request->status === LeaveRequest::STATUS_APPROVED) {
                $used = bcadd($used, $days, 2);
            } else {
                $pending = bcadd($pending, $days, 2);
            }
        }

        return [$used, $pending];
    }

    /**
     * @param  Collection<string, Employee>  $employees
     * @param  Collection<string, LeaveType>  $types
     */
    private function seedLeaves(Collection $employees, Collection $types, int $year): void
    {
        $flow = $this->activeFlowFor(LeaveRequest::class);

        foreach (self::LEAVES as [$code, $typeCode, $month, $startDay, $endDay, $halfDay, $status, $reason, $approverCode, $rejection]) {
            $employee = $employees[$code];
            $start = CarbonImmutable::create($year, $month, $startDay)->toDateString();
            $end = CarbonImmutable::create($year, $month, $endDay)->toDateString();
            $keys = ['employee_id' => $employee->id, 'leave_type_id' => $types[$typeCode]->id, 'start_date' => $start];

            $leave = LeaveRequest::query()->updateOrCreate($keys, [
                'request_number' => LeaveRequest::query()->where($keys)->value('request_number')
                    ?? $this->nextLeaveNumber($employee, $start),
                'branch_id' => $employee->currentEmployment->branch_id,
                'company_id' => $employee->currentEmployment->company_id,
                'end_date' => $end,
                'total_days' => CreateLeaveRequestAction::calculateTotalDays($start, $end, $halfDay),
                'is_half_day' => $halfDay,
                'reason' => $reason,
                'status' => $status,
                'is_locked_by_payroll' => false,
                'created_by' => $employee->user_id,
                ...$this->decision($status, $approverCode === null ? null : $employees[$approverCode], $rejection, CarbonImmutable::create($year, $month, $startDay)),
            ]);

            $this->seedFlowTrail($leave, $flow, $status, $employee, $rejection);
        }
    }

    /**
     * @return array{approved_by: ?int, approved_at: ?CarbonImmutable, rejection_reason: ?string}
     */
    private function decision(string $status, ?Employee $approver, ?string $rejection, CarbonImmutable $date): array
    {
        $decided = in_array($status, [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_REJECTED], true) && $approver !== null;

        return [
            'approved_by' => $decided ? $approver->user_id : null,
            'approved_at' => $decided ? $date->subDays(7)->setTime(10, 0) : null,
            'rejection_reason' => $status === LeaveRequest::STATUS_REJECTED ? $rejection : null,
        ];
    }

    private function seedFlowTrail(Model $document, ?ApprovalFlow $flow, string $status, Employee $employee, ?string $rejection): void
    {
        $approvalStatus = match ($status) {
            'pending_approval' => 'pending',
            'approved' => 'approved',
            'rejected' => 'rejected',
            default => null,
        };

        if ($flow === null || $approvalStatus === null || $employee->user_id === null) {
            return;
        }

        $this->seedApprovalRequest(
            $document,
            $flow,
            $approvalStatus,
            (int) $employee->user_id,
            $employee->currentEmployment?->branch_id,
            $approvalStatus === 'rejected' ? $rejection : null,
        );
    }

    private function nextLeaveNumber(Employee $employee, string $startDate): string
    {
        return app(GenerateDefaultDocumentNumberAction::class)->execute(
            documentType: LeaveRequest::DOCUMENT_TYPE,
            prefix: LeaveRequest::DOCUMENT_PREFIX,
            branchId: (int) $employee->currentEmployment->branch_id,
            date: Carbon::parse($startDate),
            companyId: $employee->currentEmployment->company_id,
            existingModel: LeaveRequest::class,
            numberColumn: 'request_number',
        );
    }

    /**
     * @param  Collection<string, Employee>  $employees
     */
    private function seedOvertimes(Collection $employees, int $year): void
    {
        $flow = $this->activeFlowFor(OvertimeRequest::class);
        $calculator = app(OvertimeMultiplierCalculator::class);

        foreach (self::OVERTIMES as [$code, $month, $day, $startTime, $endTime, $status, $reason, $approverCode, $rejection]) {
            $employee = $employees[$code];
            $date = $this->workday(CarbonImmutable::create($year, $month, $day));
            $keys = ['employee_id' => $employee->id, 'overtime_date' => $date->toDateString(), 'start_time' => $startTime];
            $calc = $calculator->calculate($date, $startTime, $endTime, false, 'workday');

            $overtime = OvertimeRequest::query()->updateOrCreate($keys, [
                'request_number' => OvertimeRequest::query()->where($keys)->value('request_number')
                    ?? $this->nextOvertimeNumber($employee, $date),
                'branch_id' => $employee->currentEmployment->branch_id,
                'company_id' => $employee->currentEmployment->company_id,
                'end_time' => $endTime,
                'is_overnight' => false,
                'day_type' => 'workday',
                'duration_minutes' => $calc['duration_minutes'],
                'multiplier_hours' => $calc['multiplier_hours'],
                'hourly_divisor_snapshot' => $calc['hourly_divisor'],
                'reason' => $reason,
                'status' => $status,
                'is_locked_by_payroll' => false,
                'created_by' => $employee->user_id,
                ...$this->decision($status, $approverCode === null ? null : $employees[$approverCode], $rejection, $date),
            ]);

            $this->seedFlowTrail($overtime, $flow, $status, $employee, $rejection);
        }
    }

    /** Geser ke hari kerja berikutnya agar tipe hari `workday` valid. */
    private function workday(CarbonImmutable $date): CarbonImmutable
    {
        while ($date->isWeekend()) {
            $date = $date->addDay();
        }

        return $date;
    }

    private function nextOvertimeNumber(Employee $employee, CarbonImmutable $date): string
    {
        return app(GenerateOvertimeRequestNumberAction::class)->execute(
            (int) $employee->currentEmployment->branch_id,
            $date,
            $employee->currentEmployment->company_id,
        );
    }
}
