<?php

namespace Database\Seeders;

use App\Actions\Hr\IngestBiometricPunchAction;
use App\Actions\Performance\ComputeAppraisalScoreAction;
use App\Models\AppraisalCycle;
use App\Models\AppraisalScore;
use App\Models\AttendanceRecord;
use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use App\Models\JobApplicant;
use App\Models\JobOffer;
use App\Models\JobVacancy;
use App\Models\KpiIndicator;
use App\Models\OvertimeRule;
use App\Models\Position;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\Biometric\BiometricDeviceToken;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo HRM lanjutan (T6D-PR8, #1398): rekrutmen, penilaian kinerja, shift, dan absensi biometrik.
 *
 * - Idempoten: setiap baris dikunci pada kode/kunci unik stabil (`updateOrCreate`/`firstOrCreate`);
 *   menjalankan ulang seeder tidak menambah baris. Tidak ada penghapusan destruktif.
 * - Karyawan diambil lewat kode `EMP-0000xx` dan penempatan aktif; perusahaan & cabang diturunkan dari
 *   penempatan itu, bukan di-hardcode. Tidak ada nama brand/domain (Rule 0). Email memakai `example.com`.
 * - Skor penilaian dihitung lewat `ComputeAppraisalScoreAction` agar `total_score` konsisten dengan
 *   rumus produksi dan bobot KPI aktif berjumlah tepat 100.
 * - Log biometrik hanya berisi cap waktu dan kode karyawan (tanpa template sidik jari/wajah).
 * - Token perangkat demo bersifat publik dan tetap: seeder ini HANYA berjalan di luar `production`.
 *
 * Dijalankan SETELAH karyawan demo, `WorkShiftSeeder`, dan `HrAttendanceDemoSeeder` (absensi demo untuk
 * tautan log biometrik). Dilewati bila prasyarat belum ada.
 */
class DemoAdvancedHrmSeeder extends Seeder
{
    /** Karyawan acuan untuk menemukan perusahaan demo aktif. */
    private const COMPANY_ANCHOR_CODE = 'EMP-000001';

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: int, 5: string, 6: string, 7: string}> */
    private const VACANCIES = [
        // [kode, judul, status, tipe, headcount, posisi, departemen, deskripsi]
        ['LOW-2027-001', 'Staf Akuntansi', 'open', 'permanent', 2, 'Koordinator', 'Keuangan', 'Membantu rekonsiliasi bank dan penutupan bulanan.'],
        ['LOW-2027-002', 'Pengemudi Armada', 'open', 'contract', 3, 'Pengemudi', 'Operasional', 'Mengemudikan kendaraan operasional antarcabang.'],
        ['LOW-2027-003', 'Pengembang Backend', 'draft', 'permanent', 1, 'Pengembang Senior', 'Teknik', 'Mengembangkan modul API dan integrasi pihak ketiga.'],
        ['LOW-2027-004', 'Staf Penjualan', 'draft', 'internship', 2, 'Manajer', 'Penjualan', 'Mendukung tim penjualan pada kunjungan klien.'],
        ['LOW-2027-005', 'Analis Data Penjualan', 'closed', 'permanent', 1, 'Koordinator', 'Penjualan', 'Menyusun laporan analisis penjualan dan proyeksi permintaan bulanan.'],
        ['LOW-2027-006', 'Teknisi Pemeliharaan Gedung', 'cancelled', 'contract', 1, 'Supervisor', 'Operasional', 'Pemeliharaan rutin instalasi listrik dan tata udara kantor.'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}> [kode lowongan, nama, email, telepon, tahap] */
    private const APPLICANTS = [
        ['LOW-2027-001', 'Nurul Hidayati', 'nurul.hidayati@example.com', '081311110001', 'applied'],
        ['LOW-2027-001', 'Yoga Pratama', 'yoga.pratama@example.com', '081311110002', 'screening'],
        ['LOW-2027-001', 'Fitriani Lestari', 'fitriani.lestari@example.com', '081311110003', 'interview'],
        ['LOW-2027-001', 'Dimas Saputra', 'dimas.saputra@example.com', '081311110004', 'offer'],
        ['LOW-2027-002', 'Eko Wibowo', 'eko.wibowo@example.com', '081311110005', 'screening'],
        ['LOW-2027-002', 'Hadi Kurniawan', 'hadi.kurniawan@example.com', '081311110006', 'rejected'],
        ['LOW-2027-002', 'Gilang Ramadhan', 'gilang.ramadhan@example.com', '081311110007', 'withdrawn'],
        ['LOW-2027-003', 'Putri Anindya', 'putri.anindya@example.com', '081311110008', 'interview'],
        ['LOW-2027-003', 'Rizky Maulana', 'rizky.maulana@example.com', '081311110009', 'applied'],
        ['LOW-2027-004', 'Maya Sari', 'maya.sari@example.com', '081311110010', 'hired'],
    ];

    /** @var list<array{0: string, 1: string, 2: int, 3: string}> [kode lowongan, email pelamar, gaji, status penawaran] */
    private const OFFERS = [
        ['LOW-2027-001', 'dimas.saputra@example.com', 7500000, 'sent'],
        ['LOW-2027-003', 'putri.anindya@example.com', 12000000, 'draft'],
        ['LOW-2027-004', 'maya.sari@example.com', 5000000, 'accepted'],
        ['LOW-2027-002', 'hadi.kurniawan@example.com', 6500000, 'declined'],
        ['LOW-2027-002', 'gilang.ramadhan@example.com', 6500000, 'expired'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: string}> [nama, mulai, selesai, status] */
    private const CYCLES = [
        ['Penilaian Semester I 2027', '2027-01-01', '2027-06-30', 'closed'],
        ['Penilaian Semester II 2027', '2027-07-01', '2027-12-31', 'active'],
        ['Penilaian Semester I 2028', '2028-01-01', '2028-06-30', 'draft'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: int}> [kode, nama, bobot, skor maks] */
    private const KPIS = [
        ['KPI-KUALITAS', 'Kualitas Kerja', '20.0000', 100],
        ['KPI-PRODUKTIVITAS', 'Produktivitas', '20.0000', 100],
        ['KPI-KEHADIRAN', 'Kehadiran dan Disiplin', '15.0000', 100],
        ['KPI-KERJASAMA', 'Kerja Sama Tim', '15.0000', 100],
        ['KPI-KOMUNIKASI', 'Komunikasi', '10.0000', 100],
        ['KPI-INISIATIF', 'Inisiatif dan Inovasi', '10.0000', 100],
        ['KPI-KEPATUHAN', 'Kepatuhan Prosedur', '10.0000', 100],
    ];

    /** @var list<array{0: string, 1: string, 2: string}> [nama siklus, kode karyawan, status penilaian] */
    private const APPRAISALS = [
        ['Penilaian Semester I 2027', 'EMP-000005', 'finalized'],
        ['Penilaian Semester I 2027', 'EMP-000006', 'finalized'],
        ['Penilaian Semester I 2027', 'EMP-000007', 'calibrated'],
        ['Penilaian Semester II 2027', 'EMP-000003', 'draft'],
        ['Penilaian Semester II 2027', 'EMP-000004', 'submitted'],
        ['Penilaian Semester II 2027', 'EMP-000005', 'calibrated'],
        ['Penilaian Semester II 2027', 'EMP-000008', 'draft'],
        ['Penilaian Semester II 2027', 'EMP-000009', 'submitted'],
    ];

    /** @var list<array{0: string, 1: int, 2: array<int, array{day: int, work_shift_id: ?int, is_off: bool}>, 3: bool}> [nama, panjang siklus, pola, aktif] */
    private const SHIFT_PATTERNS = [
        ['Rotasi Pabrik 3 Shift', 4, [
            ['day' => 1, 'work_shift_id' => 2, 'is_off' => false],
            ['day' => 2, 'work_shift_id' => 3, 'is_off' => false],
            ['day' => 3, 'work_shift_id' => 4, 'is_off' => false],
            ['day' => 4, 'work_shift_id' => null, 'is_off' => true],
        ], true],
        ['Jadwal Kantor Reguler', 6, [
            ['day' => 1, 'work_shift_id' => 1, 'is_off' => false],
            ['day' => 2, 'work_shift_id' => 1, 'is_off' => false],
            ['day' => 3, 'work_shift_id' => 1, 'is_off' => false],
            ['day' => 4, 'work_shift_id' => 1, 'is_off' => false],
            ['day' => 5, 'work_shift_id' => 1, 'is_off' => false],
            ['day' => 6, 'work_shift_id' => null, 'is_off' => true],
        ], true],
        ['Jaga Malam Gudang', 2, [
            ['day' => 1, 'work_shift_id' => 4, 'is_off' => false],
            ['day' => 2, 'work_shift_id' => null, 'is_off' => true],
        ], true],
        ['Rotasi Lama Dua Shift', 2, [
            ['day' => 1, 'work_shift_id' => 2, 'is_off' => false],
            ['day' => 2, 'work_shift_id' => 3, 'is_off' => false],
        ], false],
    ];

    /** @var list<array{0: string, 1: float, 2: float, 3: float, 4: int}> [kode shift, pengali hari kerja, akhir pekan, libur, menit minimum] */
    private const OVERTIME_RULES = [
        ['SHF-PAG', 1.5, 2.0, 3.0, 30],
        ['SHF-MAL', 1.75, 2.0, 3.0, 30],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> [nama perangkat, serial, cabang (nama), aktif] */
    private const DEVICES = [
        ['Mesin Absensi Lobi Utama', 'ZK-DEMO-LOBBY-01', 'Kantor Pusat', true],
        ['Mesin Absensi Gerbang Gudang', 'ZK-DEMO-GATE-02', 'Jakarta Selatan', true],
        ['Mesin Absensi Ruang Pelatihan', 'ZK-DEMO-TRAIN-03', 'Kantor Pusat', false],
    ];

    /**
     * Token perangkat demo: `demo-biometrik-<serial>`, lalu hanya hash SHA-256-nya yang disimpan
     * (`biometric_devices.token_hash`). Dipakai untuk uji konektor lokal (`Authorization: Bearer <token>`).
     * Token ini publik dan tidak aman untuk produksi, karena itu seluruh bagian biometrik dilewati di production.
     */
    public static function demoTokenFor(string $serialNumber): string
    {
        return 'demo-biometrik-' . strtolower($serialNumber);
    }

    public function run(): void
    {
        $company = $this->resolveCompany();
        $branch = Branch::query()->where('company_id', $company?->id)->orderBy('id')->first();

        if ($company === null || $branch === null) {
            return;
        }

        $this->seedRecruitment($company);
        $this->seedPerformance($company);
        $this->seedShiftScheduling($company);
        $this->seedBiometric($company, $branch);
    }

    private function resolveCompany(): ?Company
    {
        $employee = Employee::query()->where('employee_id', self::COMPANY_ANCHOR_CODE)->with('currentEmployment')->first();

        return $employee?->currentEmployment?->company_id
            ? Company::query()->find($employee->currentEmployment->company_id)
            : Company::query()->orderBy('id')->first();
    }

    /**
     * Karyawan demo dengan kode `EMP-0000xx` pada perusahaan aktif. Dikunci lewat kode, bukan email.
     *
     * @return array<string, Employee>
     */
    private function employeesByCode(Company $company): array
    {
        return Employee::query()
            ->where('employee_id', 'like', 'EMP-%')
            ->whereHas('currentEmployment', fn ($q) => $q->where('company_id', $company->id))
            ->get()
            ->keyBy('employee_id')
            ->all();
    }

    private function seedRecruitment(Company $company): void
    {
        $branch = Branch::query()->where('company_id', $company->id)->orderBy('id')->first();
        $positions = Position::query()->pluck('id', 'name');
        $departments = Department::query()->pluck('id', 'name');

        $vacancyIds = [];
        foreach (self::VACANCIES as [$code, $title, $status, $type, $headcount, $position, $department, $description]) {
            $vacancy = JobVacancy::query()->updateOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'branch_id' => $branch?->id,
                    'department_id' => $departments[$department] ?? null,
                    'position_id' => $positions[$position] ?? null,
                    'title' => $title,
                    'description' => $description,
                    'employment_type' => $type,
                    'headcount' => $headcount,
                    'status' => $status,
                    'opened_at' => in_array($status, ['open', 'closed', 'cancelled'], true)
                        ? now()->subDays($status === 'closed' ? 60 : 30)
                        : null,
                    'closed_at' => in_array($status, ['closed', 'cancelled'], true)
                        ? now()->subDays($status === 'closed' ? 5 : 10)
                        : null,
                ],
            );
            $vacancyIds[$code] = $vacancy->id;
        }

        $applicantIds = [];
        foreach (self::APPLICANTS as $index => [$vacancyCode, $name, $email, $phone, $stage]) {
            $applicant = JobApplicant::query()->updateOrCreate(
                ['job_vacancy_id' => $vacancyIds[$vacancyCode], 'email' => $email],
                [
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'name' => $name,
                    'phone' => $phone,
                    'source' => ['portal', 'referral', 'job_board'][$index % 3],
                    'stage' => $stage,
                    'applied_at' => now()->subDays(30 - $index * 2),
                    'notes' => null,
                ],
            );
            $applicantIds[$email] = $applicant->id;
        }

        foreach (self::OFFERS as [$vacancyCode, $email, $salary, $status]) {
            $applicantId = $applicantIds[$email] ?? null;

            if ($applicantId === null) {
                continue;
            }

            JobOffer::query()->updateOrCreate(
                ['job_applicant_id' => $applicantId],
                [
                    'company_id' => $company->id,
                    // Posisi penawaran diturunkan dari lowongan asal, bukan dari nama jabatan tetap.
                    'position_id' => JobVacancy::query()->whereKey($vacancyIds[$vacancyCode])->value('position_id'),
                    'salary' => $salary,
                    'status' => $status,
                    'offered_at' => $status === 'draft'
                        ? null
                        : now()->subDays($status === 'expired' ? 30 : 7),
                    'responded_at' => in_array($status, ['accepted', 'declined'], true)
                        ? now()->subDays($status === 'accepted' ? 2 : 3)
                        : null,
                    'notes' => null,
                ],
            );
        }
    }

    private function seedPerformance(Company $company): void
    {
        $employees = $this->employeesByCode($company);
        $branchId = Branch::query()->where('company_id', $company->id)->value('id');

        foreach (self::KPIS as [$code, $name, $weight, $maxScore]) {
            KpiIndicator::query()->updateOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                ['name' => $name, 'weight' => $weight, 'max_score' => $maxScore, 'is_active' => true],
            );
        }

        $cycles = [];
        foreach (self::CYCLES as [$name, $start, $end, $status]) {
            $cycles[$name] = AppraisalCycle::query()->updateOrCreate(
                ['company_id' => $company->id, 'name' => $name, 'period_start' => $start],
                [
                    'branch_id' => $branchId,
                    'period_end' => $end,
                    'status' => $status,
                    'closed_at' => $status === 'closed' ? Carbon::parse($end)->endOfDay() : null,
                ],
            );
        }

        $indicators = KpiIndicator::query()
            ->where('company_id', $company->id)
            ->whereIn('code', array_column(self::KPIS, 0))
            ->get()
            ->keyBy('id');

        $compute = app(ComputeAppraisalScoreAction::class);

        foreach (self::APPRAISALS as [$cycleName, $employeeCode, $status]) {
            $employee = $employees[$employeeCode] ?? null;
            $cycle = $cycles[$cycleName] ?? null;

            if ($employee === null || $cycle === null) {
                continue;
            }

            $appraisal = EmployeeAppraisal::query()->updateOrCreate(
                ['appraisal_cycle_id' => $cycle->id, 'employee_id' => $employee->id],
                [
                    'company_id' => $company->id,
                    'branch_id' => $branchId,
                    'status' => $status,
                    'notes' => null,
                    'submitted_at' => in_array($status, ['submitted', 'calibrated', 'finalized'], true) ? now()->subDays(10) : null,
                    'calibrated_at' => in_array($status, ['calibrated', 'finalized'], true) ? now()->subDays(6) : null,
                    'finalized_at' => $status === 'finalized' ? now()->subDays(3) : null,
                ],
            );

            $lines = [];
            foreach ($indicators as $indicator) {
                // Skor deterministik per karyawan dan indikator: 72–96 dari skor maks (tanpa acak).
                $score = (string) (72 + (($employee->id + $indicator->id) % 25));

                AppraisalScore::query()->updateOrCreate(
                    ['employee_appraisal_id' => $appraisal->id, 'kpi_indicator_id' => $indicator->id],
                    ['score' => $score, 'weighted_score' => '0'],
                );

                $lines[] = ['score' => $score, 'max_score' => $indicator->max_score, 'weight' => $indicator->weight];
            }

            $result = $compute->handle($lines);
            $appraisal->forceFill(['total_score' => $result['total']])->save();

            foreach ($indicators->values() as $index => $indicator) {
                AppraisalScore::query()
                    ->where('employee_appraisal_id', $appraisal->id)
                    ->where('kpi_indicator_id', $indicator->id)
                    ->update(['weighted_score' => $result['weighted'][$index]]);
            }
        }
    }

    private function seedShiftScheduling(Company $company): void
    {
        $employees = $this->employeesByCode($company);
        $branch = Branch::query()->where('company_id', $company->id)->orderBy('id')->first();

        $patterns = [];
        foreach (self::SHIFT_PATTERNS as [$name, $cycleDays, $pattern, $isActive]) {
            $patterns[$name] = ShiftPattern::query()->updateOrCreate(
                ['company_id' => $company->id, 'name' => $name],
                [
                    'branch_id' => $branch?->id,
                    'cycle_days' => $cycleDays,
                    'pattern' => $pattern,
                    'is_active' => $isActive,
                ],
            );
        }

        $rotations = [
            ['Rotasi Pabrik 3 Shift', 'EMP-000006', '2027-01-04', null, ShiftRotation::STATUS_ACTIVE],
            ['Rotasi Pabrik 3 Shift', 'EMP-000007', '2027-01-04', null, ShiftRotation::STATUS_ACTIVE],
            ['Rotasi Pabrik 3 Shift', 'EMP-000008', '2027-01-04', null, ShiftRotation::STATUS_ACTIVE],
            ['Jadwal Kantor Reguler', 'EMP-000003', '2027-01-01', null, ShiftRotation::STATUS_ACTIVE],
            ['Jadwal Kantor Reguler', 'EMP-000004', '2027-01-01', null, ShiftRotation::STATUS_ACTIVE],
            ['Jadwal Kantor Reguler', 'EMP-000007', '2026-07-01', '2026-12-31', ShiftRotation::STATUS_ENDED],
            ['Jaga Malam Gudang', 'EMP-000009', '2027-01-01', null, ShiftRotation::STATUS_ACTIVE],
        ];

        foreach ($rotations as [$patternName, $employeeCode, $start, $end, $status]) {
            $employee = $employees[$employeeCode] ?? null;
            $pattern = $patterns[$patternName] ?? null;

            if ($employee === null || $pattern === null) {
                continue;
            }

            ShiftRotation::query()->updateOrCreate(
                ['shift_pattern_id' => $pattern->id, 'employee_id' => $employee->id, 'start_date' => $start],
                ['company_id' => $company->id, 'end_date' => $end, 'status' => $status],
            );
        }

        $this->seedSwapRequests($company, $employees);
        $this->seedOvertimeRules($company);
    }

    /**
     * Pengajuan tukar shift di seluruh status (pending, approved, rejected, cancelled),
     * memakai pemohon dan target yang berbeda.
     *
     * @param  array<string, Employee>  $employees
     */
    private function seedSwapRequests(Company $company, array $employees): void
    {
        $branchId = Branch::query()->where('company_id', $company->id)->value('id');
        $morning = WorkShift::query()->where('code', 'SHF-PAG')->value('id');
        $afternoon = WorkShift::query()->where('code', 'SHF-SIA')->value('id');
        $deciderId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $swaps = [
            // [pemohon, target, tanggal, shift pemohon, shift target, status, alasan, hari keputusan]
            ['EMP-000006', 'EMP-000007', '2027-03-12', $morning, $afternoon, ShiftSwapRequest::STATUS_PENDING, 'Ada keperluan keluarga pada sore hari.', null],
            ['EMP-000007', 'EMP-000008', '2027-03-05', $afternoon, $morning, ShiftSwapRequest::STATUS_APPROVED, 'Menghadiri jadwal kontrol kesehatan.', 2],
            ['EMP-000008', 'EMP-000009', '2027-03-08', $morning, $afternoon, ShiftSwapRequest::STATUS_REJECTED, 'Jadwal pelatihan internal pada hari tersebut.', 1],
            ['EMP-000009', 'EMP-000006', '2027-03-15', $afternoon, $morning, ShiftSwapRequest::STATUS_CANCELLED, 'Rencana cuti keluarga dibatalkan.', null],
        ];

        foreach ($swaps as [$requester, $target, $date, $requesterShift, $targetShift, $status, $reason, $decidedDaysAgo]) {
            $from = $employees[$requester] ?? null;
            $to = $employees[$target] ?? null;

            if ($from === null || $to === null) {
                continue;
            }

            if ($requesterShift === null || $targetShift === null) {
                continue;
            }

            $decided = in_array($status, [ShiftSwapRequest::STATUS_APPROVED, ShiftSwapRequest::STATUS_REJECTED], true);

            ShiftSwapRequest::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'requester_employee_id' => $from->id,
                    'work_date' => $date,
                ],
                [
                    'branch_id' => $branchId,
                    'target_employee_id' => $to->id,
                    'requester_shift_id' => $requesterShift,
                    'target_shift_id' => $targetShift,
                    'status' => $status,
                    'reason' => $reason,
                    'decided_by_user_id' => $decided ? $deciderId : null,
                    'decided_at' => $decided && $decidedDaysAgo !== null
                        ? Carbon::parse($date)->subDays($decidedDaysAgo)
                        : null,
                ],
            );
        }
    }

    private function seedOvertimeRules(Company $company): void
    {
        foreach (self::OVERTIME_RULES as [$shiftCode, $weekday, $weekend, $holiday, $minMinutes]) {
            $shiftId = WorkShift::query()->where('code', $shiftCode)->value('id');

            OvertimeRule::query()->updateOrCreate(
                ['company_id' => $company->id, 'work_shift_id' => $shiftId],
                [
                    'weekday_multiplier' => $weekday,
                    'weekend_multiplier' => $weekend,
                    'holiday_multiplier' => $holiday,
                    'min_minutes' => $minMinutes,
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedBiometric(Company $company, Branch $branch): void
    {
        // Token demo tetap tidak boleh berada di produksi.
        if (app()->environment('production')) {
            return;
        }

        $branchByName = Branch::query()->where('company_id', $company->id)->pluck('id', 'name');

        foreach (self::DEVICES as [$name, $serial, $branchName, $isActive]) {
            BiometricDevice::query()->updateOrCreate(
                ['company_id' => $company->id, 'serial_number' => $serial],
                [
                    'branch_id' => $branchByName[$branchName] ?? $branch->id,
                    'name' => $name,
                    // `token_hash` unik global: tiap perangkat memakai token demo turunan dari serialnya
                    // (deterministik, sehingga seed ulang menghasilkan hash yang sama).
                    'token_hash' => BiometricDeviceToken::hash(self::demoTokenFor($serial)),
                    'last_seen_at' => $isActive ? now()->subHours(2) : now()->subDays(30),
                    'is_active' => $isActive,
                ],
            );
        }

        $device = BiometricDevice::query()->where('company_id', $company->id)->where('serial_number', self::DEVICES[0][1])->first();

        if ($device === null) {
            return;
        }

        $this->seedPunches($company, $device);
    }

    /**
     * 12 log punch demo untuk karyawan terdaftar ditambah satu punch error dari kode karyawan
     * yang tidak terdaftar. Sengaja TIDAK memanggil `IngestBiometricPunchAction`: jalur itu meng-upsert
     * `AttendanceRecord` dan melempar 422 bila hari itu terkunci payroll, sehingga bisa mengubah absensi
     * dan payroll demo. Seeder hanya menulis log dengan `dedupe_hash` yang sama dengan produksi
     * (`IngestBiometricPunchAction::dedupeHash`), dan menautkan `attendance_record_id` hanya bila absensi
     * untuk hari itu sudah ada. Idempoten lewat unique `(biometric_device_id, dedupe_hash)`.
     */
    private function seedPunches(Company $company, BiometricDevice $device): void
    {
        $employees = $this->employeesByCode($company);
        $punches = [];

        // 6 hari kerja terakhir x 2 karyawan x masuk/keluar = 24 kandidat; diambil 12 pertama
        // (6 pasang masuk/keluar) agar jumlahnya tetap dan deterministik.
        $codes = ['EMP-000003', 'EMP-000004'];
        $workDays = [];
        for ($offset = 1; count($workDays) < 6; $offset++) {
            $date = now()->subDays($offset)->startOfDay();
            if (! $date->isWeekend()) {
                $workDays[] = $date;
            }
        }

        foreach ($workDays as $date) {
            foreach ($codes as $code) {
                $punches[] = [$code, $date->copy()->setTime(7, 55), BiometricAttendanceLog::DIRECTION_IN];
                $punches[] = [$code, $date->copy()->setTime(17, 5), BiometricAttendanceLog::DIRECTION_OUT];
            }
        }

        // 6 hari kerja x 2 karyawan x masuk/keluar = 24 kandidat; 12 pertama dipakai agar jumlahnya deterministik.
        $punches = array_slice($punches, 0, 12);

        foreach ($punches as [$code, $punchedAt, $direction]) {
            $employee = $employees[$code] ?? null;
            $employment = $employee?->currentEmployment;
            $punchedAtUtc = $punchedAt->copy()->utc();
            $dedupeHash = IngestBiometricPunchAction::dedupeHash($device->id, $code, $punchedAtUtc, $direction);

            $attendanceId = $employment === null ? null : AttendanceRecord::query()
                ->where('employee_id', $employment->employee_id)
                ->where('attendance_date', $punchedAt->toDateString())
                ->value('id');

            BiometricAttendanceLog::query()->updateOrCreate(
                ['biometric_device_id' => $device->id, 'dedupe_hash' => $dedupeHash],
                [
                    'company_id' => $company->id,
                    'employee_id' => $employment?->employee_id,
                    'employee_code' => $code,
                    'punched_at' => $punchedAtUtc,
                    'direction' => $direction,
                    'raw_payload' => null,
                    'attendance_record_id' => $attendanceId,
                    'processed_at' => $attendanceId === null ? null : now(),
                    'error_code' => $employment === null ? BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND : null,
                ],
            );
        }

        // Satu punch belum terproses dari kode karyawan yang tidak terdaftar (status error).
        $unknownCode = 'EMP-009999';
        $unknownPunchedAt = Carbon::parse('2026-12-15 12:15:00')->utc();
        $unknownDedupeHash = IngestBiometricPunchAction::dedupeHash(
            $device->id,
            $unknownCode,
            $unknownPunchedAt,
            BiometricAttendanceLog::DIRECTION_UNKNOWN,
        );

        BiometricAttendanceLog::query()->updateOrCreate(
            ['biometric_device_id' => $device->id, 'dedupe_hash' => $unknownDedupeHash],
            [
                'company_id' => $company->id,
                'employee_id' => null,
                'employee_code' => $unknownCode,
                'punched_at' => $unknownPunchedAt,
                'direction' => BiometricAttendanceLog::DIRECTION_UNKNOWN,
                'raw_payload' => null,
                'attendance_record_id' => null,
                'processed_at' => null,
                'error_code' => BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND,
            ],
        );
    }
}
