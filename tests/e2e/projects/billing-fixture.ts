import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Data khusus satu test penagihan/profitabilitas proyek (T4C-PR6, #1120). Setiap pemanggilan membuat
 * cabang, pelanggan, proyek (dengan tarif anggota), timesheet disetujui bertanggal di 2026 (tahun fiskal
 * demo yang terbuka), milestone tercapai, dan biaya aktual bertag proyek, semuanya bertoken unik, sehingga
 * test mandiri: tidak bergantung pada data demo, urutan, atau test lain. Tidak ada nama cabang yang di-hardcode.
 *
 * Status proyek sengaja `draft` (bukan `active`): penagihan dan pengakuan hanya menolak `cancelled`/`internal`,
 * sedangkan proyek aktif berbobot Rp100 juta menumpuk di KPI "Nilai Kontrak Aktif" daftar proyek dan membuat
 * spec lain (KPI ponsel di projects-wbs) terpotong. Fixture tidak boleh mencemari agregat spec lain.
 */
export type BillingFixture = {
    token: string;
    projectUlid: string;
    projectNumber: string;
    projectName: string;
    userEmail: string;
    customerName: string;
};

export const BILLING_PASSWORD = 'password';

/** Nilai kunci fixture; angka dipilih agar hasil BCMath mudah diperiksa. */
export const BILLING_EXPECTED = {
    timeAndMaterialEntryAmount: '2000000.00',
    milestoneAmount: '5000000.00',
    contractValue: '100000000.00',
    budgetAmount: '50000000.00',
    actualCost: '10000000.00',
    expectedCompletionPercent: '20',
    expectedRecognized: '20000000.00',
} as const;

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

export function uniqueBillingToken(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

export function createBillingFixture(
    token: string,
    billingType: 'time_and_material' | 'milestone',
): BillingFixture {
    const lower = token.toLowerCase();
    const userEmail = `penagihan-${lower}@perusahaan.contoh`;
    const projectName = `Proyek Penagihan ${token}`;
    const permissions = [
        'project',
        'project.bill',
        'project.recognize_revenue',
        'project_profitability_report',
        'project_timesheet',
        'customer_invoice',
        'journal_entry',
    ];

    const php = [
        `$branch = \\App\\Models\\Branch::factory()->create();`,
        `$user = \\App\\Models\\User::factory()->create(['name' => 'Penagih ${token}', 'email' => '${userEmail}']);`,
        `$employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => 'Penagih ${token}', 'email' => '${userEmail}']);`,
        `\\App\\Models\\Employment::factory()->withBranch($branch->id)->create(['employee_id' => $employee->id, 'is_current' => true, 'company_id' => $branch->company_id]);`,
        `$ids = collect(${JSON.stringify(permissions).replace(/"/g, "'")})->map(fn ($p) => \\App\\Models\\Permission::firstOrCreate(['name' => $p], ['display_name' => $p])->id)->all();`,
        `$employee->permissions()->sync($ids);`,
        // Pakai ulang pelanggan aktif yang sudah ada (jangan menambah pelanggan baru per test: menggeser data halaman 1 /customers).
        `$customer = \\App\\Models\\Customer::query()->where('status', 'active')->orderBy('id')->first() ?? \\App\\Models\\Customer::factory()->active()->create();`,
        `$project = \\App\\Models\\Project::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'name' => '${projectName}', 'status' => 'draft', 'billing_type' => '${billingType}', 'contract_value' => '${BILLING_EXPECTED.contractValue}', 'budget_amount' => '${BILLING_EXPECTED.budgetAmount}']);`,
        `$task = \\App\\Models\\ProjectTask::factory()->create(['project_id' => $project->id, 'code' => '1', 'name' => 'Implementasi ${token}']);`,
        // Timesheet disetujui: 8 jam x Rp250.000 = Rp2.000.000 dapat ditagih (mode T&M).
        `$sheet = \\App\\Models\\ProjectTimesheet::factory()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'status' => 'approved', 'week_start_date' => '2026-02-02', 'week_end_date' => '2026-02-08']);`,
        `\\App\\Models\\ProjectTimesheetEntry::query()->create(['project_timesheet_id' => $sheet->id, 'project_id' => $project->id, 'project_task_id' => $task->id, 'work_date' => '2026-02-02', 'hours' => '8.00', 'is_billable' => true, 'hourly_cost_rate' => '100000.00', 'hourly_bill_rate' => '250000.00', 'cost_amount' => '800000.00', 'billable_amount' => '${BILLING_EXPECTED.timeAndMaterialEntryAmount}']);`,
        // Milestone tercapai (mode milestone).
        `\\App\\Models\\ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 1, 'name' => 'Termin Awal ${token}', 'status' => 'achieved', 'amount' => '${BILLING_EXPECTED.milestoneAmount}']);`,
        // Biaya aktual bertag proyek lewat jurnal posted (sumber tunggal profitabilitas dan pengakuan).
        `$coa = \\App\\Models\\CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();`,
        `$acc = fn (string $code) => \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail()->id;`,
        `app(\\App\\Actions\\JournalEntries\\CreateJournalEntryAction::class)->execute(['entry_date' => '2026-02-10', 'description' => 'Biaya instalasi proyek ${token}', 'status' => 'posted', 'branch_id' => $branch->id, 'lines' => [['account_id' => $acc('52000'), 'project_id' => $project->id, 'debit' => '${BILLING_EXPECTED.actualCost}', 'credit' => '0.00'], ['account_id' => $acc('11110'), 'debit' => '0.00', 'credit' => '${BILLING_EXPECTED.actualCost}']]]);`,
        `echo json_encode(['ulid' => $project->ulid, 'number' => $project->project_number, 'customer' => $customer->name]) . PHP_EOL;`,
    ].join('\n');

    const line = runTinker(php)
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.startsWith('{'))
        .pop();
    if (!line) throw new Error('Fixture penagihan tidak mencetak JSON.');
    const parsed = JSON.parse(line) as {
        ulid: string;
        number: string;
        customer: string;
    };

    return {
        token,
        projectUlid: parsed.ulid,
        projectNumber: parsed.number,
        projectName,
        userEmail,
        customerName: parsed.customer,
    };
}
