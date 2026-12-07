import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Data khusus satu test timesheet proyek (#1111). Setiap pemanggilan membuat cabang, proyek,
 * tugas WBS, karyawan ESS (anggota proyek), approver, dan satu absensi dengan token unik,
 * sehingga test mandiri: tidak bergantung pada data demo, urutan, atau test lain.
 */
export const TIMESHEET_PASSWORD = 'password';

/** Senin tetap (2031-03-03) agar tidak bentrok dengan data minggu berjalan. */
export const TIMESHEET_WEEK_START = '2031-03-03';
export const TIMESHEET_WEEK_INPUT = '03/03/2031';

export type TimesheetFixture = {
    token: string;
    employeeId: number;
    employeeName: string;
    employeeEmail: string;
    approverEmail: string;
    projectName: string;
    projectId: number;
    taskId: number;
    taskLabel: string;
};

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

export function uniqueToken(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

export function createTimesheetFixture(token: string): TimesheetFixture {
    const lower = token.toLowerCase();
    const employeeEmail = `ts-${lower}@perusahaan.contoh`;
    const approverEmail = `ts-approver-${lower}@perusahaan.contoh`;
    const employeeName = `Karyawan Timesheet ${token}`;
    const projectName = `Proyek Timesheet ${token}`;
    const taskLabel = `1.1 · Analisis ${token}`;

    const php = [
        `$branch = \\App\\Models\\Branch::factory()->create(['name' => 'Cabang Timesheet ${token}']);`,
        `$make = function (string $name, string $email, array $permissions) use ($branch) {`,
        `    $user = \\App\\Models\\User::factory()->create(['name' => $name, 'email' => $email]);`,
        `    $employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => $name, 'email' => $email]);`,
        `    \\App\\Models\\Employment::factory()->withBranch($branch->id)->create(['employee_id' => $employee->id, 'is_current' => true, 'company_id' => $branch->company_id]);`,
        `    $ids = collect($permissions)->map(fn ($p) => \\App\\Models\\Permission::firstOrCreate(['name' => $p], ['display_name' => $p])->id)->all();`,
        `    $employee->permissions()->sync($ids);`,
        `    return $employee;`,
        `};`,
        `$employee = $make('${employeeName}', '${employeeEmail}', ['ess', 'project']);`,
        `$approver = $make('Approver Timesheet ${token}', '${approverEmail}', ['project_timesheet', 'project_timesheet.approve']);`,
        `$project = \\App\\Models\\Project::factory()->create(['branch_id' => $branch->id, 'name' => '${projectName}', 'status' => 'active']);`,
        `$task = \\App\\Models\\ProjectTask::factory()->create(['project_id' => $project->id, 'code' => '1.1', 'name' => 'Analisis ${token}']);`,
        `\\App\\Models\\ProjectMember::factory()->create(['project_id' => $project->id, 'employee_id' => $employee->id, 'hourly_cost_rate' => '75000.00', 'hourly_bill_rate' => '150000.00']);`,
        `\\App\\Models\\AttendanceRecord::factory()->create(['employee_id' => $employee->id, 'branch_id' => $branch->id, 'company_id' => $branch->company_id, 'attendance_date' => '${TIMESHEET_WEEK_START}', 'status' => 'present', 'work_minutes' => 480, 'clock_in_at' => '${TIMESHEET_WEEK_START} 08:00:00', 'clock_out_at' => '${TIMESHEET_WEEK_START} 16:00:00']);`,
        `echo json_encode(['employeeId' => $employee->id, 'projectId' => $project->id, 'taskId' => $task->id]) . PHP_EOL;`,
    ].join('\n');

    const line = runTinker(php)
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.startsWith('{'))
        .pop();
    if (!line) throw new Error('Fixture timesheet tidak mencetak JSON.');
    const ids = JSON.parse(line) as {
        employeeId: number;
        projectId: number;
        taskId: number;
    };

    return {
        token,
        employeeId: ids.employeeId,
        employeeName,
        employeeEmail,
        approverEmail,
        projectName,
        projectId: ids.projectId,
        taskId: ids.taskId,
        taskLabel,
    };
}
