<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\Projects\BillProjectAction;
use App\Actions\Projects\PostProjectLaborAbsorptionAction;
use App\Actions\Projects\RecognizeProjectRevenueAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Data demo modul Proyek & PSA (T4C-PR6, #1120): proyek aktif dan selesai, WBS, anggota tim, timesheet
 * (disetujui, diajukan, draf), milestone, serapan biaya tenaga kerja, beban langsung, dan pengakuan
 * pendapatan PSAK 115 untuk tiap mode penagihan (tarif tetap, waktu & bahan, milestone, internal).
 *
 * Idempoten: kunci alami `project_number` / `timesheet_number` / (proyek, kode|karyawan|urutan); seed ulang
 * memperbarui baris yang sama. Jurnal dibuat lewat action aplikasi dan dilewati bila sudah ada
 * (serapan tenaga kerja bertanda per timesheet, pengakuan unik per proyek-periode, beban langsung bertanda
 * referensi tetap). Semua nominal BCMath. Dilewati bila data master (cabang, pelanggan, karyawan, COA) belum ada.
 *
 * Kelengkapan tahap (#1163): proyek `draft` dan `cancelled`; milestone `billed` (tertaut faktur draf lewat BillProjectAction,
 * tanpa jurnal); pengakuan pendapatan `draft` dan `reversed` pada periode lampau tanpa jurnal sehingga GL dan posisi kontrak
 * (hanya pengakuan `posted` yang dihitung) tidak berubah.
 */
class ProjectDemoSeeder extends Seeder
{
    /** Awalan referensi jurnal beban langsung demo; dipakai untuk mendeteksi jurnal yang sudah dibuat. */
    public const DIRECT_COST_REFERENCE = 'BL-PRJ';

    /** @var list<array<string, mixed>> */
    private const PROJECTS = [
        [
            'number' => 'PRJ-2026-0001',
            'name' => 'Implementasi Sistem Manajemen Gudang',
            'billing_type' => 'time_and_material',
            'status' => 'active',
            'contract_value' => '48000000.00',
            'budget_amount' => '30000000.00',
            'start' => '2026-01-12',
            'end' => '2026-09-30',
        ],
        [
            'number' => 'PRJ-2026-0002',
            'name' => 'Pembangunan Jaringan Kantor Cabang',
            'billing_type' => 'fixed_price',
            'status' => 'active',
            'contract_value' => '32000000.00',
            'budget_amount' => '21000000.00',
            'start' => '2026-02-02',
            'end' => '2026-08-31',
        ],
        [
            'number' => 'PRJ-2026-0003',
            'name' => 'Renovasi Ruang Pamer Pelanggan',
            'billing_type' => 'milestone',
            'status' => 'active',
            'contract_value' => '75000000.00',
            'budget_amount' => '52000000.00',
            'start' => '2026-01-26',
            'end' => '2026-11-27',
        ],
        [
            'number' => 'PRJ-2026-0004',
            'name' => 'Migrasi Data Keuangan Tahun Berjalan',
            'billing_type' => 'fixed_price',
            'status' => 'completed',
            'contract_value' => '15000000.00',
            'budget_amount' => '6000000.00',
            'start' => '2025-11-03',
            'end' => '2026-02-27',
        ],
        [
            'number' => 'PRJ-2026-0005',
            'name' => 'Pengembangan Portal Karyawan Internal',
            'billing_type' => 'internal',
            'status' => 'on_hold',
            'contract_value' => '0.00',
            'budget_amount' => '8000000.00',
            'start' => '2026-03-02',
            'end' => '2026-10-30',
        ],
        [
            'number' => 'PRJ-2026-0006',
            'name' => 'Penataan Ulang Gudang Distribusi Regional',
            'billing_type' => 'fixed_price',
            'status' => 'draft',
            'contract_value' => '40000000.00',
            'budget_amount' => '26000000.00',
            'start' => '2026-12-14',
            'end' => '2027-02-26',
        ],
        [
            'number' => 'PRJ-2026-0007',
            'name' => 'Pengadaan Sistem Pemantauan Armada',
            'billing_type' => 'milestone',
            'status' => 'cancelled',
            'contract_value' => '28000000.00',
            'budget_amount' => '18000000.00',
            'start' => '2026-03-16',
            'end' => '2026-07-31',
        ],
    ];

    /**
     * Anggota tim per proyek: [indeks karyawan, peran, tarif biaya, tarif tagih].
     *
     * @var array<string, list<array{0: int, 1: string, 2: string, 3: string}>>
     */
    private const MEMBERS = [
        'PRJ-2026-0001' => [[0, 'Manajer Proyek', '150000.00', '350000.00'], [1, 'Analis Sistem', '110000.00', '275000.00'], [2, 'Konsultan Implementasi', '95000.00', '240000.00']],
        'PRJ-2026-0002' => [[1, 'Insinyur Jaringan', '120000.00', '0.00'], [2, 'Teknisi Lapangan', '80000.00', '0.00']],
        'PRJ-2026-0003' => [[0, 'Pengawas Proyek', '140000.00', '0.00'], [2, 'Koordinator Lapangan', '85000.00', '0.00']],
        'PRJ-2026-0004' => [[1, 'Analis Data', '115000.00', '0.00']],
        'PRJ-2026-0005' => [[2, 'Pengembang Perangkat Lunak', '100000.00', '0.00']],
        'PRJ-2026-0006' => [[0, 'Manajer Proyek', '140000.00', '0.00']],
    ];

    /**
     * Struktur WBS per proyek: [kode, nama, status, jam estimasi, anggaran].
     *
     * @var array<string, list<array{0: string, 1: string, 2: string, 3: string, 4: string}>>
     */
    private const TASKS = [
        'PRJ-2026-0001' => [['1', 'Analisis kebutuhan gudang', 'completed', '120.00', '4000000.00'], ['2', 'Konfigurasi dan integrasi sistem', 'in_progress', '320.00', '14000000.00'], ['3', 'Pelatihan dan serah terima', 'todo', '80.00', '3000000.00']],
        'PRJ-2026-0002' => [['1', 'Survei lokasi dan desain topologi', 'completed', '60.00', '2500000.00'], ['2', 'Pemasangan perangkat dan kabel', 'in_progress', '200.00', '11000000.00']],
        'PRJ-2026-0003' => [['1', 'Desain interior dan perizinan', 'completed', '90.00', '7000000.00'], ['2', 'Pekerjaan sipil dan finishing', 'in_progress', '400.00', '33000000.00'], ['3', 'Instalasi pencahayaan dan display', 'todo', '120.00', '9000000.00']],
        'PRJ-2026-0004' => [['1', 'Pemetaan akun dan pembersihan data', 'completed', '70.00', '2500000.00'], ['2', 'Migrasi dan rekonsiliasi saldo', 'completed', '90.00', '3000000.00']],
        'PRJ-2026-0005' => [['1', 'Perancangan antarmuka portal', 'in_progress', '150.00', '4000000.00']],
        'PRJ-2026-0006' => [['1', 'Penyusunan lingkup dan rencana kerja', 'todo', '40.00', '1500000.00']],
        'PRJ-2026-0007' => [['1', 'Survei kebutuhan awal', 'completed', '24.00', '900000.00'], ['2', 'Penyusunan proposal teknis', 'cancelled', '60.00', '2100000.00']],
    ];

    /**
     * Milestone proyek berpola milestone/tarif tetap: [urutan, nama, jatuh tempo, nilai, status].
     *
     * @var array<string, list<array{0: int, 1: string, 2: string, 3: string, 4: string}>>
     */
    private const MILESTONES = [
        'PRJ-2026-0003' => [[1, 'Uang muka dan desain disetujui', '2026-02-13', '22500000.00', 'achieved'], [2, 'Pekerjaan sipil selesai 60 persen', '2026-06-26', '30000000.00', 'pending'], [3, 'Serah terima akhir', '2026-11-27', '22500000.00', 'pending']],
        'PRJ-2026-0002' => [[1, 'Desain topologi disetujui', '2026-03-13', '9600000.00', 'achieved'], [2, 'Instalasi selesai dan uji koneksi', '2026-08-28', '22400000.00', 'pending']],
        'PRJ-2026-0004' => [[1, 'Migrasi saldo awal selesai', '2026-01-30', '9000000.00', 'achieved'], [2, 'Rekonsiliasi dan serah terima', '2026-02-27', '6000000.00', 'achieved']],
        'PRJ-2026-0006' => [[1, 'Uang muka dan pengesahan lingkup', '2026-12-18', '10000000.00', 'pending']],
        'PRJ-2026-0007' => [[1, 'Uang muka pengadaan perangkat', '2026-04-10', '8400000.00', 'cancelled']],
    ];

    /**
     * Pengakuan pendapatan tanpa jurnal pada periode lampau: [proyek, status, tahun-bulan, estimasi biaya, biaya aktual, catatan].
     * Hanya pengakuan `posted` yang dihitung posisi kontrak, dan periode lampau tidak dapat diakui ulang lewat aksi.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private const STAGE_RECOGNITIONS = [
        ['PRJ-2026-0002', ProjectRevenueRecognition::STATUS_DRAFT, '2026-02', '21000000.00', '1050000.00', 'Draf perhitungan awal menunggu verifikasi biaya aktual.'],
        ['PRJ-2026-0001', ProjectRevenueRecognition::STATUS_REVERSED, '2026-02', '30000000.00', '1500000.00', 'Dibatalkan karena estimasi total biaya direvisi.'],
    ];

    /**
     * Timesheet mingguan: [nomor, indeks karyawan, awal minggu, status, [[proyek, kode tugas, jam]]].
     *
     * @var list<array{0: string, 1: int, 2: string, 3: string, 4: list<array{0: string, 1: string, 2: string}>}>
     */
    private const TIMESHEETS = [
        ['TS-2026-0001', 1, '2026-02-02', 'approved', [['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '8.00']]],
        ['TS-2026-0002', 2, '2026-02-02', 'approved', [['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '8.00'], ['PRJ-2026-0001', '1', '6.00'], ['PRJ-2026-0001', '1', '8.00']]],
        ['TS-2026-0003', 1, '2026-03-02', 'approved', [['PRJ-2026-0001', '2', '8.00'], ['PRJ-2026-0001', '2', '8.00'], ['PRJ-2026-0001', '2', '8.00'], ['PRJ-2026-0001', '2', '7.00'], ['PRJ-2026-0001', '2', '8.00']]],
        ['TS-2026-0004', 0, '2026-03-02', 'approved', [['PRJ-2026-0001', '2', '4.00'], ['PRJ-2026-0001', '2', '4.00'], ['PRJ-2026-0001', '2', '4.00']]],
        ['TS-2026-0005', 2, '2026-03-02', 'approved', [['PRJ-2026-0002', '2', '8.00'], ['PRJ-2026-0002', '2', '8.00'], ['PRJ-2026-0002', '2', '8.00'], ['PRJ-2026-0002', '2', '8.00']]],
        ['TS-2026-0006', 1, '2026-04-06', 'submitted', [['PRJ-2026-0001', '2', '8.00'], ['PRJ-2026-0001', '2', '8.00'], ['PRJ-2026-0001', '2', '8.00']]],
        ['TS-2026-0007', 2, '2026-04-06', 'draft', [['PRJ-2026-0001', '3', '4.00'], ['PRJ-2026-0002', '2', '4.00']]],
        ['TS-2026-0008', 0, '2026-04-06', 'rejected', [['PRJ-2026-0003', '2', '8.00']]],
        ['TS-2026-0009', 1, '2026-01-19', 'approved', [['PRJ-2026-0004', '2', '8.00'], ['PRJ-2026-0004', '2', '8.00'], ['PRJ-2026-0004', '2', '8.00'], ['PRJ-2026-0004', '2', '8.00']]],
    ];

    /**
     * Beban langsung non-tenaga kerja bertag proyek: [kode akun beban, nilai, tanggal, proyek, uraian].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    private const DIRECT_COSTS = [
        ['52000', '4250000.00', '2026-02-16', 'PRJ-2026-0002', 'Pembelian perangkat jaringan'],
        ['52000', '7800000.00', '2026-03-09', 'PRJ-2026-0003', 'Material pekerjaan sipil'],
        ['52000', '1800000.00', '2026-02-09', 'PRJ-2026-0004', 'Lisensi alat migrasi data'],
    ];

    public function run(): void
    {
        $branch = Branch::query()->orderBy('id')->first();
        $customers = Customer::query()->where('status', 'active')->orderBy('id')->take(3)->get();
        $employees = Employee::query()->whereHas('currentEmployment')->orderBy('id')->take(3)->get();
        $userId = User::query()->where('email', config('app.admin'))->value('id') ?? User::query()->value('id');

        if ($branch === null || $customers->isEmpty() || $employees->count() < 3 || $userId === null) {
            return;
        }

        $projects = [];

        foreach (self::PROJECTS as $index => $row) {
            $projects[$row['number']] = $this->seedProject($row, $branch, $customers[$index % $customers->count()], $employees[0]);
        }

        foreach ($projects as $number => $project) {
            $this->seedMembers($project, self::MEMBERS[$number] ?? [], $employees);
            $this->seedTasks($project, self::TASKS[$number] ?? []);
            $this->seedMilestones($project, self::MILESTONES[$number] ?? []);
        }

        foreach (self::TIMESHEETS as $row) {
            $this->seedTimesheet($row, $projects, $employees, $branch, (int) $userId);
        }

        $this->absorbApprovedLabor();
        $this->seedDirectCosts($projects);
        $this->seedRecognitions($projects, (int) $userId);
        $this->seedStageRecognitions($projects, (int) $userId);
        $this->billAchievedMilestone($projects['PRJ-2026-0004'], (int) $userId);
        $this->closeCompletedProjects($projects);
    }

    /**
     * Proyek selesai dibuat aktif dulu: jurnal bertag proyek tertutup ditolak (T4C-PR3a), sehingga status
     * `completed` baru dipasang setelah biaya, serapan, dan pengakuan pendapatan tercatat.
     *
     * @param  array<string, Project>  $projects
     */
    private function closeCompletedProjects(array $projects): void
    {
        foreach (self::PROJECTS as $row) {
            if ($row['status'] === 'completed') {
                $projects[$row['number']]->forceFill(['status' => 'completed'])->save();
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function seedProject(array $row, Branch $branch, Customer $customer, Employee $manager): Project
    {
        $internal = $row['billing_type'] === 'internal';

        return Project::query()->updateOrCreate(
            ['project_number' => $row['number']],
            [
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'customer_id' => $internal ? null : $customer->id,
                'project_manager_id' => $manager->id,
                'name' => $row['name'],
                'billing_type' => $row['billing_type'],
                // `completed` dipasang di akhir run() (lihat closeCompletedProjects) agar jurnal bertag proyek lolos guard.
                'status' => $row['status'] === 'completed' ? 'active' : $row['status'],
                'contract_value' => $row['contract_value'],
                'budget_amount' => $row['budget_amount'],
                'start_date' => $row['start'],
                'target_end_date' => $row['end'],
                'actual_end_date' => $row['status'] === 'completed' ? $row['end'] : null,
            ],
        );
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3: string}>  $members
     * @param  Collection<int, Employee>  $employees
     */
    private function seedMembers(Project $project, array $members, $employees): void
    {
        foreach ($members as [$employeeIndex, $role, $costRate, $billRate]) {
            ProjectMember::query()->updateOrCreate(
                ['project_id' => $project->id, 'employee_id' => $employees[$employeeIndex]->id],
                ['role' => $role, 'hourly_cost_rate' => $costRate, 'hourly_bill_rate' => $billRate, 'is_active' => true],
            );
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: string}>  $tasks
     */
    private function seedTasks(Project $project, array $tasks): void
    {
        foreach ($tasks as $order => [$code, $name, $status, $hours, $budget]) {
            ProjectTask::query()->updateOrCreate(
                ['project_id' => $project->id, 'code' => $code],
                ['name' => $name, 'status' => $status, 'estimated_hours' => $hours, 'budget_amount' => $budget, 'sort_order' => $order + 1],
            );
        }
    }

    /**
     * Milestone yang sudah tertaut faktur tidak diubah statusnya agar seed ulang tidak merusak penagihan.
     *
     * @param  list<array{0: int, 1: string, 2: string, 3: string, 4: string}>  $milestones
     */
    private function seedMilestones(Project $project, array $milestones): void
    {
        foreach ($milestones as [$sequence, $name, $due, $amount, $status]) {
            $existing = ProjectMilestone::query()->where('project_id', $project->id)->where('sequence', $sequence)->first();
            $values = ['name' => $name, 'due_date' => $due, 'amount' => $amount];

            if ($existing === null || $existing->customer_invoice_id === null) {
                $values['status'] = $status;
            }

            ProjectMilestone::query()->updateOrCreate(['project_id' => $project->id, 'sequence' => $sequence], $values);
        }
    }

    /**
     * Satu baris entri per hari kerja (Senin dst) sehingga jam harian wajar dan rentang minggu valid.
     *
     * @param  array{0: string, 1: int, 2: string, 3: string, 4: list<array{0: string, 1: string, 2: string}>}  $row
     * @param  array<string, Project>  $projects
     * @param  Collection<int, Employee>  $employees
     */
    private function seedTimesheet(array $row, array $projects, $employees, Branch $branch, int $userId): void
    {
        [$number, $employeeIndex, $weekStart, $status, $lines] = $row;
        $employee = $employees[$employeeIndex];
        $start = Carbon::parse($weekStart);
        $isApproved = $status === ProjectTimesheet::STATUS_APPROVED;

        $sheet = ProjectTimesheet::query()->updateOrCreate(
            ['timesheet_number' => $number],
            [
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'employee_id' => $employee->id,
                'week_start_date' => $start->toDateString(),
                'week_end_date' => $start->copy()->addDays(6)->toDateString(),
                'status' => $status,
                'created_by' => $userId,
                'submitted_by' => $status === 'draft' ? null : $userId,
                'submitted_at' => $status === 'draft' ? null : $start->copy()->addDays(5),
                'approved_by' => $isApproved ? $userId : null,
                'approved_at' => $isApproved ? $start->copy()->addDays(7) : null,
                'rejected_by' => $status === 'rejected' ? $userId : null,
                'rejected_at' => $status === 'rejected' ? $start->copy()->addDays(7) : null,
                'rejection_reason' => $status === 'rejected' ? 'Rincian pekerjaan belum sesuai dengan tugas proyek.' : null,
            ],
        );

        $totals = ['hours' => '0.00', 'billable_hours' => '0.00', 'cost' => '0.00', 'billable' => '0.00'];
        $keep = [];

        foreach ($lines as $dayOffset => [$projectNumber, $taskCode, $hours]) {
            $project = $projects[$projectNumber];
            $member = ProjectMember::query()->where('project_id', $project->id)->where('employee_id', $employee->id)->first();
            $costRate = $member !== null ? bcadd((string) $member->hourly_cost_rate, '0', 2) : '0.00';
            $billRate = $member !== null ? bcadd((string) $member->hourly_bill_rate, '0', 2) : '0.00';
            $billable = $project->billing_type === 'time_and_material' && bccomp($billRate, '0', 2) > 0;
            $task = ProjectTask::query()->where('project_id', $project->id)->where('code', $taskCode)->first();
            $costAmount = bcmul($hours, $costRate, 2);
            $billAmount = $billable ? bcmul($hours, $billRate, 2) : '0.00';

            // Baris yang sudah ditagih tidak disentuh agar tautan faktur dan nilai tagih tetap utuh.
            $existing = ProjectTimesheetEntry::query()
                ->where('project_timesheet_id', $sheet->id)
                ->where('work_date', $start->copy()->addDays($dayOffset)->toDateString())
                ->first();

            $entry = $existing ?? new ProjectTimesheetEntry;

            if ($entry->customer_invoice_id === null) {
                $entry->fill([
                    'project_timesheet_id' => $sheet->id,
                    'project_id' => $project->id,
                    'project_task_id' => $task?->id,
                    'work_date' => $start->copy()->addDays($dayOffset)->toDateString(),
                    'hours' => $hours,
                    'is_billable' => $billable,
                    'hourly_cost_rate' => $costRate,
                    'hourly_bill_rate' => $billRate,
                    'cost_amount' => $costAmount,
                    'billable_amount' => $billAmount,
                    'description' => $task?->name,
                ])->save();
            }

            $keep[] = $entry->id;
            $totals['hours'] = bcadd($totals['hours'], $hours, 2);
            $totals['cost'] = bcadd($totals['cost'], $costAmount, 2);

            if ($billable) {
                $totals['billable_hours'] = bcadd($totals['billable_hours'], $hours, 2);
                $totals['billable'] = bcadd($totals['billable'], $billAmount, 2);
            }
        }

        ProjectTimesheetEntry::query()->where('project_timesheet_id', $sheet->id)->whereNotIn('id', $keep)->whereNull('customer_invoice_id')->delete();

        $sheet->forceFill([
            'total_hours' => $totals['hours'],
            'total_billable_hours' => $totals['billable_hours'],
            'total_cost_amount' => $totals['cost'],
            'total_billable_amount' => $totals['billable'],
        ])->save();
    }

    /**
     * Serapan biaya tenaga kerja timesheet disetujui (Dr 51300 / Cr 52100); dilewati bila sudah diserap.
     */
    private function absorbApprovedLabor(): void
    {
        $action = app(PostProjectLaborAbsorptionAction::class);

        ProjectTimesheet::query()
            ->where('status', ProjectTimesheet::STATUS_APPROVED)
            ->whereNull('labor_absorption_journal_entry_id')
            ->where('total_cost_amount', '>', 0)
            ->orderBy('week_start_date')
            ->get()
            ->each(function (ProjectTimesheet $sheet) use ($action): void {
                try {
                    $action->execute($sheet, Carbon::parse($sheet->week_end_date)->toDateString());
                } catch (ValidationException|ApiErrorException) {
                    // Periode tertutup atau akun belum tersedia: biarkan timesheet tanpa serapan.
                }
            });
    }

    /**
     * @param  array<string, Project>  $projects
     */
    private function seedDirectCosts(array $projects): void
    {
        $createJournal = app(CreateJournalEntryAction::class);
        $accounts = app(ResolveControlAccountAction::class);

        foreach (self::DIRECT_COSTS as $index => [$expenseCode, $amount, $date, $projectNumber, $description]) {
            $reference = sprintf('%s-%04d', self::DIRECT_COST_REFERENCE, $index + 1);

            if (JournalEntry::query()->where('reference', $reference)->exists()) {
                continue;
            }

            try {
                $createJournal->execute([
                    'entry_date' => $date,
                    'reference' => $reference,
                    'description' => $description,
                    'status' => 'posted',
                    'journal_type' => 'general',
                    'branch_id' => $projects[$projectNumber]->branch_id,
                    'lines' => [
                        ['account_id' => $accounts->execute($expenseCode, $date)->id, 'project_id' => $projects[$projectNumber]->id, 'debit' => $amount, 'credit' => '0.00', 'memo' => $description],
                        ['account_id' => $accounts->execute('11110', $date)->id, 'debit' => '0.00', 'credit' => $amount, 'memo' => $description],
                    ],
                ]);
            } catch (ValidationException|ApiErrorException) {
                // Periode tertutup atau akun belum tersedia: lewati beban langsung demo ini.
            }
        }
    }

    /**
     * Pengakuan berstatus draf/dibatalkan: baris saja, tanpa jurnal. Kunci alami (proyek, tahun, bulan).
     *
     * @param  array<string, Project>  $projects
     */
    private function seedStageRecognitions(array $projects, int $userId): void
    {
        foreach (self::STAGE_RECOGNITIONS as [$number, $status, $month, $estimate, $actual, $notes]) {
            $project = $projects[$number];
            $period = Carbon::createFromFormat('Y-m-d', $month . '-01')->endOfMonth();
            $progress = bcdiv($actual, $estimate, 4);
            $cumulative = bcmul((string) $project->contract_value, $progress, 2);

            ProjectRevenueRecognition::query()->updateOrCreate(
                ['project_id' => $project->id, 'period_year' => $period->year, 'period_month' => $period->month],
                [
                    'company_id' => $project->company_id,
                    'branch_id' => $project->branch_id,
                    'recognition_date' => $period->toDateString(),
                    'estimated_total_cost' => $estimate,
                    'actual_cost_to_date' => $actual,
                    'completion_percentage' => bcmul($progress, '100', 4),
                    'cumulative_recognized_revenue' => $cumulative,
                    'period_recognized_revenue' => $cumulative,
                    'unbilled_revenue_delta' => $cumulative,
                    'deferred_revenue_delta' => '0.00',
                    'journal_entry_id' => null,
                    'status' => $status,
                    'notes' => $notes,
                    'created_by' => $userId,
                ],
            );
        }
    }

    /**
     * Termin kedua proyek selesai ditagih lewat action aplikasi: faktur draf bertanggal hari ini (tahun fiskal terbuka),
     * milestone menjadi `billed` dan tertaut faktur. Dilewati bila sudah tertagih.
     */
    private function billAchievedMilestone(Project $project, int $userId): void
    {
        $milestone = ProjectMilestone::query()->where('project_id', $project->id)->where('sequence', 2)->first();

        if ($milestone === null || $milestone->isBilled() || $milestone->status !== 'achieved') {
            return;
        }

        try {
            app(BillProjectAction::class)->execute($project, [
                'invoice_date' => Carbon::today()->toDateString(),
                'milestone_ids' => [(int) $milestone->id],
                'notes' => 'Penagihan termin serah terima ' . $project->project_number,
            ], $userId);
        } catch (ValidationException|ApiErrorException) {
            // Tahun fiskal/periode terbuka belum tersedia: termin dibiarkan `achieved`.
        }
    }

    /**
     * Pengakuan pendapatan PSAK 115 per proyek berpendapatan; periode yang sudah diakui dilewati (unik proyek-periode).
     *
     * @param  array<string, Project>  $projects
     */
    private function seedRecognitions(array $projects, int $userId): void
    {
        $action = app(RecognizeProjectRevenueAction::class);

        foreach ([
            ['PRJ-2026-0001', '2026-03-31', '30000000.00'],
            ['PRJ-2026-0002', '2026-03-31', '21000000.00'],
            ['PRJ-2026-0003', '2026-03-31', '52000000.00'],
            ['PRJ-2026-0004', '2026-02-28', '5500000.00'],
        ] as [$number, $date, $estimate]) {
            $project = $projects[$number];
            $period = Carbon::parse($date);

            if (ProjectRevenueRecognition::query()->where('project_id', $project->id)->where('period_year', $period->year)->where('period_month', $period->month)->exists()) {
                continue;
            }

            try {
                $action->execute($project, $date, $estimate, 'Pengakuan pendapatan bulanan sesuai persentase penyelesaian.', $userId);
            } catch (ValidationException|ApiErrorException) {
                // Belum ada biaya aktual atau periode tertutup: tidak ada pendapatan yang dapat diakui.
            }
        }
    }
}
