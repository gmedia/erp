<?php

namespace Database\Seeders;

use App\Actions\Hr\CalculatePayrollRunAction;
use App\Actions\Hr\CancelPayrollRunAction;
use App\Actions\Hr\CreatePayrollRunAction;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\EmployeeSalaryComponent;
use App\Models\Employment;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\Position;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use Carbon\CarbonImmutable;
use Database\Factories\EmployeeHrProfileFactory;
use Database\Seeders\Concerns\SeedsApprovalRequests;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * Data demo penggajian (T3A-PR8, #1066): alur persetujuan payroll, profil HR + gaji pokok untuk
 * karyawan demo, dan satu payroll run reguler yang sudah dihitung.
 *
 * SoD: approver payroll (`manager.hr@example.com`) adalah karyawan Kantor Pusat, sehingga run demo
 * dibuat di cabang lain (Jakarta Selatan) berisi karyawan tanpa akun login. Dengan begitu run bisa
 * diajukan dan disetujui tanpa terhalang `EnforcesApprovalSoD` (penerima gaji tidak boleh menyetujui).
 *
 * Run demo mencakup semua tahap (draft, calculated, pending_approval, approved, rejected, posted, paid,
 * cancelled), masing-masing pada periode berbeda di tahun fiskal berjalan agar slot (cabang, periode, jenis)
 * tidak bentrok. Tahap posted/paid ditandai tanpa jurnal baru, sehingga saldo buku besar demo tidak berubah.
 *
 * Idempoten: kunci profil = `employee_id`, gaji = (karyawan, komponen, `effective_from`), alur =
 * `code`, run = (cabang, periode, jenis). Dijalankan SETELAH karyawan demo, `Pph21TerSeeder`,
 * `BpjsRateSeeder`, dan `PayrollComponentSeeder`. Dilewati bila prasyarat belum ada.
 */
class PayrollSampleDataSeeder extends Seeder
{
    use SeedsApprovalRequests;

    private const FLOW_CODE = 'persetujuan_payroll';

    private const EFFECTIVE_FROM = '2026-01-01';

    private const RUN_YEAR = 2026;

    private const RUN_MONTH = 11;

    /**
     * Tahap run demo (selain `calculated` bulan RUN_MONTH): status => bulan periode.
     *
     * @var array<string, int>
     */
    private const STAGE_MONTHS = [
        PayrollRun::STATUS_DRAFT => 12,
        PayrollRun::STATUS_PENDING_APPROVAL => 10,
        PayrollRun::STATUS_APPROVED => 9,
        PayrollRun::STATUS_POSTED => 8,
        PayrollRun::STATUS_PAID => 7,
        PayrollRun::STATUS_REJECTED => 6,
        PayrollRun::STATUS_CANCELLED => 5,
    ];

    /** @var array<int, string> */
    private const MONTH_NAMES = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    /**
     * Profil per kode karyawan demo. NIK/NPWP/rekening berformat produksi (16 digit/16 digit/10 digit).
     *
     * @var array<string, array{ptkp: string, marital: string, dependents: int, nik: string, npwp: string, bank: string, account: string, holder: string}>
     */
    private const PROFILES = [
        'EMP-000001' => ['ptkp' => 'K/2', 'marital' => 'married', 'dependents' => 2, 'nik' => '3174015508850001', 'npwp' => '0912345678901001', 'bank' => 'Bank Central Asia', 'account' => '8201234501', 'holder' => 'Rina Kartika'],
        'EMP-000002' => ['ptkp' => 'K/1', 'marital' => 'married', 'dependents' => 1, 'nik' => '3174021203900002', 'npwp' => '0912345678902002', 'bank' => 'Bank Mandiri', 'account' => '1230045678', 'holder' => 'Admin User'],
        'EMP-000003' => ['ptkp' => 'K/3', 'marital' => 'married', 'dependents' => 3, 'nik' => '3174032007820003', 'npwp' => '0912345678903003', 'bank' => 'Bank Rakyat Indonesia', 'account' => '0345678901', 'holder' => 'Hendra Wijaya'],
        'EMP-000004' => ['ptkp' => 'K/2', 'marital' => 'married', 'dependents' => 2, 'nik' => '3174044411780004', 'npwp' => '0912345678904004', 'bank' => 'Bank Central Asia', 'account' => '8209876543', 'holder' => 'Dewi Anggraini'],
        'EMP-000005' => ['ptkp' => 'TK/0', 'marital' => 'single', 'dependents' => 0, 'nik' => '3174051509960005', 'npwp' => '0912345678905005', 'bank' => 'Bank Negara Indonesia', 'account' => '0567890123', 'holder' => 'Agus Prasetyo'],
        'EMP-000006' => ['ptkp' => 'TK/0', 'marital' => 'single', 'dependents' => 0, 'nik' => '3174061001940006', 'npwp' => '0912345678906006', 'bank' => 'Bank Central Asia', 'account' => '8205551234', 'holder' => 'Budi Santoso'],
        'EMP-000007' => ['ptkp' => 'K/0', 'marital' => 'married', 'dependents' => 0, 'nik' => '3174072306910007', 'npwp' => '0912345678907007', 'bank' => 'Bank Mandiri', 'account' => '1230098765', 'holder' => 'Agus Setiawan'],
        'EMP-000008' => ['ptkp' => 'K/1', 'marital' => 'married', 'dependents' => 1, 'nik' => '3174081811880008', 'npwp' => '0912345678908008', 'bank' => 'Bank Rakyat Indonesia', 'account' => '0345512345', 'holder' => 'Joko Susilo'],
        'EMP-000009' => ['ptkp' => 'K/1', 'marital' => 'married', 'dependents' => 1, 'nik' => '3174096204930009', 'npwp' => '0912345678909009', 'bank' => 'Bank Central Asia', 'account' => '8203334455', 'holder' => 'Siti Nurhaliza'],
        'EMP-000010' => ['ptkp' => 'TK/0', 'marital' => 'single', 'dependents' => 0, 'nik' => '3174101407950010', 'npwp' => '0912345678910010', 'bank' => 'Bank Mandiri', 'account' => '1230077889', 'holder' => 'Rudi Hartono'],
    ];

    /** Cabang demo untuk payroll run; approver payroll bukan karyawan aktif di cabang ini. */
    private const RUN_BRANCH_NAME = 'Jakarta Selatan';

    /**
     * Karyawan penerima gaji run demo: staf cabang tanpa akun login (bukan approver).
     *
     * @var array<string, array{name: string, email: string, phone: string, department: string, position: string, salary: int, years: int}>
     */
    private const BRANCH_STAFF = [
        'EMP-000009' => ['name' => 'Siti Nurhaliza', 'email' => 'siti.nurhaliza@example.com', 'phone' => '081234567821', 'department' => DemoMasterData::DEPARTMENT_SALES, 'position' => DemoMasterData::POSITION_LEAD, 'salary' => 11000000, 'years' => 2],
        'EMP-000010' => ['name' => 'Rudi Hartono', 'email' => 'rudi.hartono@example.com', 'phone' => '081234567822', 'department' => DemoMasterData::DEPARTMENT_OPERATIONS, 'position' => DemoMasterData::POSITION_LEAD, 'salary' => 9500000, 'years' => 1],
    ];

    /** Tunjangan tetap bulanan di luar gaji pokok. */
    private const POSITION_ALLOWANCE = '1500000';

    private const TRANSPORT_ALLOWANCE = '500000';

    public function run(): void
    {
        $components = PayrollComponent::query()
            ->whereIn('code', ['BASIC_SALARY', 'POSITION_ALLOWANCE', 'TRANSPORT_ALLOWANCE'])
            ->get()
            ->keyBy('code');

        if ($components->count() < 3) {
            return;
        }

        $branch = Branch::query()->where('name', self::RUN_BRANCH_NAME)->first();

        if ($branch !== null) {
            $this->seedBranchStaff($branch);
        }

        $employees = Employee::query()
            ->whereIn('employee_id', array_keys(self::PROFILES))
            ->with('currentEmployment')
            ->get();

        if ($employees->isEmpty()) {
            return;
        }

        foreach ($employees as $employee) {
            $employment = $employee->currentEmployment;
            $profile = self::PROFILES[$employee->employee_id] ?? null;

            if ($employment === null || $profile === null || $employment->branch_id === null) {
                continue;
            }

            $this->seedProfile($employee, $profile);
            $this->seedSalary($employee, $employment, $components);
        }

        $flow = $this->seedApprovalFlow();

        if ($flow !== null && $branch !== null) {
            $this->seedCalculatedRun($branch->id);
            $this->seedStageRuns($branch->id, $flow);
        }
    }

    /**
     * @param  array{ptkp: string, marital: string, dependents: int, nik: string, npwp: string, bank: string, account: string, holder: string}  $profile
     */
    private function seedProfile(Employee $employee, array $profile): void
    {
        EmployeeHrProfile::query()->firstOrCreate(
            ['employee_id' => $employee->id],
            [
                'company_id' => $employee->currentEmployment?->company_id,
                'ptkp_status' => $profile['ptkp'],
                'marital_status' => $profile['marital'],
                'dependents_count' => $profile['dependents'],
                'tax_calculation_method' => 'gross',
                'jkk_risk_group' => 'low',
                'is_bpjs_kesehatan_enrolled' => true,
                'is_bpjs_ketenagakerjaan_enrolled' => true,
                'bank_name' => $profile['bank'],
                'bank_branch' => 'KCP Sudirman',
                'bank_account_holder' => $profile['holder'],
                ...EmployeeHrProfileFactory::piiColumns('nik', $profile['nik']),
                ...EmployeeHrProfileFactory::piiColumns('npwp_16', $profile['npwp']),
                ...EmployeeHrProfileFactory::piiColumns('bank_account_number', $profile['account']),
            ],
        );
    }

    /**
     * Gaji pokok dari penempatan aktif; tunjangan tetap bernilai sama untuk semua karyawan demo.
     *
     * @param  Collection<string, PayrollComponent>  $components
     */
    private function seedSalary(Employee $employee, Employment $employment, $components): void
    {
        $amounts = [
            'BASIC_SALARY' => bcadd((string) $employment->salary, '0', 2),
            'POSITION_ALLOWANCE' => self::POSITION_ALLOWANCE . '.00',
            'TRANSPORT_ALLOWANCE' => self::TRANSPORT_ALLOWANCE . '.00',
        ];

        foreach ($amounts as $code => $amount) {
            EmployeeSalaryComponent::query()->updateOrCreate(
                [
                    'employee_id' => $employee->id,
                    'payroll_component_id' => $components[$code]->id,
                    'effective_from' => self::EFFECTIVE_FROM,
                ],
                ['amount' => $amount, 'effective_to' => null, 'is_active' => true],
            );
        }
    }

    /**
     * Persetujuan payroll: satu langkah oleh manajer HR. Karyawan penerima gaji dan pengaju tidak
     * boleh menyetujui (SoD), sehingga approver harus akun di luar daftar penerima gaji.
     */
    private function seedApprovalFlow(): ?ApprovalFlow
    {
        $approver = User::query()->where('email', 'manager.hr@example.com')->first()
            ?? User::query()->where('email', config('app.admin'))->first();

        if ($approver === null) {
            return null;
        }

        // Master dibuat sebelum transaksi pertama; created_at hanya saat insert (idempoten).
        $isNew = ! ApprovalFlow::query()->where('code', self::FLOW_CODE)->exists();

        $flow = ApprovalFlow::query()->updateOrCreate(
            ['code' => self::FLOW_CODE],
            [
                'name' => 'Persetujuan Payroll',
                'approvable_type' => PayrollRun::class,
                'description' => 'Persetujuan satu tahap untuk payroll run bulanan.',
                'is_active' => true,
                'conditions' => null,
                'created_by' => $approver->id,
            ] + ($isNew ? ['created_at' => now()->subMonths(14)] : []),
        );

        ApprovalFlowStep::query()->updateOrCreate(
            ['approval_flow_id' => $flow->id, 'step_order' => 1],
            ['name' => 'Persetujuan Manajer HR', 'approver_type' => 'user', 'approver_user_id' => $approver->id],
        );

        return $flow;
    }

    /**
     * Karyawan cabang demo (tanpa akun login) beserta penempatan aktifnya. Idempoten: kunci = kode karyawan.
     */
    private function seedBranchStaff(Branch $branch): void
    {
        $companyId = $branch->company_id ?? Company::query()->value('id');

        if ($companyId === null) {
            return;
        }

        foreach (self::BRANCH_STAFF as $code => $person) {
            $employee = Employee::query()->firstOrCreate(
                ['employee_id' => $code],
                [
                    'name' => $person['name'],
                    'email' => $person['email'],
                    'phone' => $person['phone'],
                    'user_id' => null,
                ],
            );

            Employment::query()->firstOrCreate(
                ['employee_id' => $employee->id, 'is_current' => true],
                [
                    'company_id' => $companyId,
                    'department_id' => Department::query()->where('name', $person['department'])->value('id'),
                    'position_id' => Position::query()->where('name', $person['position'])->value('id'),
                    'branch_id' => $branch->id,
                    'salary' => $person['salary'],
                    'hire_date' => now()->subYears($person['years'])->toDateString(),
                    'employment_status' => 'regular',
                ],
            );
        }
    }

    /**
     * Run reguler periode demo, dihitung sekali. Run yang sudah ada dibiarkan apa adanya
     * (tidak dihitung ulang) agar seed ulang tidak mengubah status/angka yang sudah berjalan.
     */
    private function seedCalculatedRun(int $branchId): void
    {
        $this->createCalculatedRun($branchId, $this->runYear(), self::RUN_MONTH);
    }

    private function runYear(): int
    {
        $name = DemoCalendar::currentFiscalYear()?->name;

        return $name !== null && ctype_digit((string) $name) ? (int) $name : self::RUN_YEAR;
    }

    /**
     * Run baru dihitung sekali; null bila periode itu sudah punya run aktif (seed ulang tidak menyentuhnya).
     */
    private function createCalculatedRun(int $branchId, int $year, int $month, ?string $notes = null): ?PayrollRun
    {
        $exists = PayrollRun::query()
            ->where('branch_id', $branchId)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->where('run_type', PayrollRun::TYPE_REGULAR)
            ->exists();

        if ($exists) {
            return null;
        }

        $run = app(CreatePayrollRunAction::class)->execute([
            'branch_id' => $branchId,
            'company_id' => null,
            'period_year' => $year,
            'period_month' => $month,
            'run_type' => PayrollRun::TYPE_REGULAR,
            'notes' => $notes ?? "Penggajian reguler {$this->periodLabel($year, $month)}.",
        ]);

        return app(CalculatePayrollRunAction::class)->execute($run);
    }

    private function periodLabel(int $year, int $month): string
    {
        return self::MONTH_NAMES[$month] . ' ' . $year;
    }

    /**
     * Run pada tahap lain di periode berbeda. Tidak ada jurnal baru: `journal_entry_id` tetap null.
     */
    private function seedStageRuns(int $branchId, ApprovalFlow $flow): void
    {
        $year = $this->runYear();
        $approverId = (int) $flow->steps()->value('approver_user_id');
        $submitter = $this->resolveSubmitter($approverId);

        foreach (self::STAGE_MONTHS as $status => $month) {
            if ($status === PayrollRun::STATUS_DRAFT) {
                $this->seedDraftRun($branchId, $year, $month);

                continue;
            }

            $run = $this->createCalculatedRun($branchId, $year, $month, $this->stageNotes($status, $year, $month));

            if ($run !== null) {
                $this->advanceToStage($run, $status, $flow, $submitter);
            }
        }
    }

    /**
     * Pengaju run: bukan admin dan bukan approver (SoD); utamakan staf demo, lalu pengguna lain mana pun.
     */
    private function resolveSubmitter(int $approverId): ?User
    {
        $preferred = User::query()->where('email', 'rina.kartika@example.com')->where('id', '!=', $approverId)->first();

        return $preferred ?? User::query()
            ->where('id', '!=', $approverId)
            ->where('email', '!=', (string) config('app.admin'))
            ->orderBy('id')
            ->first()
            ?? User::query()->where('id', '!=', $approverId)->orderBy('id')->first();
    }

    private function stageNotes(string $status, int $year, int $month): string
    {
        $period = $this->periodLabel($year, $month);

        return match ($status) {
            PayrollRun::STATUS_REJECTED => "Penggajian reguler {$period} dikembalikan untuk koreksi data lembur.",
            PayrollRun::STATUS_CANCELLED => "Penggajian reguler {$period} dibatalkan karena periode dihitung ulang.",
            default => "Penggajian reguler {$period}.",
        };
    }

    /**
     * Draft = run yang baru dibuat dan belum dihitung.
     */
    private function seedDraftRun(int $branchId, int $year, int $month): void
    {
        $exists = PayrollRun::query()
            ->where('branch_id', $branchId)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->where('run_type', PayrollRun::TYPE_REGULAR)
            ->exists();

        if (! $exists) {
            app(CreatePayrollRunAction::class)->execute([
                'branch_id' => $branchId,
                'company_id' => null,
                'period_year' => $year,
                'period_month' => $month,
                'run_type' => PayrollRun::TYPE_REGULAR,
                'notes' => "Penggajian reguler {$this->periodLabel($year, $month)}.",
            ]);
        }
    }

    private function advanceToStage(PayrollRun $run, string $status, ApprovalFlow $flow, ?User $submitter): void
    {
        if ($status === PayrollRun::STATUS_CANCELLED) {
            app(CancelPayrollRunAction::class)->execute($run);

            return;
        }

        $approverId = (int) $flow->steps()->value('approver_user_id');
        $submitterId = $submitter === null ? $approverId : (int) $submitter->id;
        $decided = $this->decisionTime($run);
        $attributes = ['status' => $status, 'submitted_by' => $submitterId];

        if (in_array($status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID], true)) {
            $attributes += ['approved_by' => $approverId, 'approved_at' => $decided];
        }

        if (in_array($status, [PayrollRun::STATUS_POSTED, PayrollRun::STATUS_PAID], true)) {
            $attributes += ['posted_by' => $submitterId, 'posted_at' => $decided->addDay()];
        }

        if ($status === PayrollRun::STATUS_PAID) {
            $attributes += ['paid_by' => $submitterId, 'paid_at' => $decided->addDays(2)];
        }

        $run->update($attributes);

        $this->seedRunApproval($run, $flow, $status, $submitterId, $decided);
    }

    private function seedRunApproval(PayrollRun $run, ApprovalFlow $flow, string $status, int $submitterId, CarbonImmutable $decided): void
    {
        $approvalStatus = match ($status) {
            PayrollRun::STATUS_PENDING_APPROVAL => 'pending',
            PayrollRun::STATUS_REJECTED => 'rejected',
            default => 'approved',
        };

        $flow->loadMissing('steps');
        $this->seedApprovalRequest(
            $run,
            $flow,
            $approvalStatus,
            $submitterId,
            $run->branch_id,
            $approvalStatus === 'rejected' ? 'Data lembur perlu dikoreksi sebelum disetujui.' : null,
            $decided->subDay(),
            $decided,
        );
    }

    /** Immutable: addDay()/addDays() menghasilkan instans baru sehingga approved < posted < paid. */
    private function decisionTime(PayrollRun $run): CarbonImmutable
    {
        return CarbonImmutable::create($run->period_year, $run->period_month, 1)->endOfMonth()->startOfDay()->addHours(10);
    }
}
