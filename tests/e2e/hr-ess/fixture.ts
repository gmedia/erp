import { execFileSync } from 'node:child_process';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Data khusus satu run spec ESS (#1068). Setiap pemanggilan membuat cabang, pengguna,
 * karyawan, saldo cuti, dan slip gaji miliknya sendiri dengan token unik, sehingga spec
 * mandiri: tidak bergantung pada data demo, urutan, atau test lain.
 */
export const ESS_PASSWORD = 'password';

export type EssFixture = {
    email: string;
    year: number;
    leaveTypeName: string;
    attachmentLeaveTypeName: string;
    paidDocumentNumber: string;
    draftDocumentNumber: string;
    paidPeriodMonth: number;
    nikMasked: string;
};

export type EssAccounts = {
    unlinkedEmail: string;
    noAccessEmail: string;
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

/** Karyawan ber-izin `ess` dengan penempatan cabang, saldo cuti, dan dua payroll run (paid + draft). */
export function createEssFixture(token: string): EssFixture {
    const year = new Date().getFullYear();
    const email = `ess-${token.toLowerCase()}@perusahaan.contoh`;
    const leaveTypeName = `Cuti Tahunan ${token}`;
    const attachmentLeaveTypeName = `Cuti Sakit ${token}`;
    const paidDocumentNumber = `PAY-ESS-${token}-A`;
    const draftDocumentNumber = `PAY-ESS-${token}-B`;
    const paidPeriodMonth = 1 + (Number.parseInt(token.slice(-2), 36) % 11);
    const nikMasked = '************1234';

    const php = [
        `$branch = \\App\\Models\\Branch::factory()->create(['name' => 'Cabang ESS ${token}']);`,
        `$user = \\App\\Models\\User::factory()->create(['name' => 'Karyawan ESS ${token}', 'email' => '${email}']);`,
        `$employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => 'Karyawan ESS ${token}', 'email' => '${email}']);`,
        `\\App\\Models\\Employment::factory()->withBranch($branch->id)->create(['employee_id' => $employee->id, 'is_current' => true, 'company_id' => $branch->company_id]);`,
        `$permission = \\App\\Models\\Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Employee Self Service']);`,
        `$employee->permissions()->sync([$permission->id]);`,
        `$leaveType = \\App\\Models\\LeaveType::factory()->create(['code' => 'LT${token}', 'name' => '${leaveTypeName}']);`,
        `$sickType = \\App\\Models\\LeaveType::factory()->create(['code' => 'LS${token}', 'name' => '${attachmentLeaveTypeName}', 'requires_attachment' => true]);`,
        `foreach ([$leaveType, $sickType] as $type) {`,
        `    \\App\\Models\\EmployeeLeaveBalance::factory()->create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => ${year}]);`,
        `}`,
        `$paidRun = \\App\\Models\\PayrollRun::factory()->create(['branch_id' => $branch->id, 'document_number' => '${paidDocumentNumber}', 'period_year' => 2026, 'period_month' => ${paidPeriodMonth}, 'status' => \\App\\Models\\PayrollRun::STATUS_PAID]);`,
        `$draftRun = \\App\\Models\\PayrollRun::factory()->create(['branch_id' => $branch->id, 'document_number' => '${draftDocumentNumber}', 'period_year' => 2026, 'period_month' => ${paidPeriodMonth === 12 ? 1 : paidPeriodMonth + 1}, 'status' => \\App\\Models\\PayrollRun::STATUS_DRAFT]);`,
        `$item = \\App\\Models\\PayrollItem::factory()->create(['payroll_run_id' => $paidRun->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id, 'nik_masked' => '${nikMasked}', 'base_salary' => '8000000.00', 'gross_income' => '8500000.00', 'bpjs_jht_employee' => '160000.00', 'pph21_amount' => '125808.00', 'net_pay' => '8214192.00']);`,
        `\\App\\Models\\PayrollItem::factory()->create(['payroll_run_id' => $draftRun->id, 'employee_id' => $employee->id, 'branch_id' => $branch->id]);`,
        `foreach ([['BASIC_SALARY', 'Gaji Pokok', 'earning', true, '8000000.00'], ['ALLOWANCE_TRANSPORT', 'Tunjangan Transport', 'allowance', true, '500000.00'], ['BPJS_JHT_EE', 'JHT (Karyawan)', 'bpjs_employee', false, '160000.00'], ['PPH21', 'PPh 21', 'tax', false, '125808.00']] as [$code, $name, $category, $taxable, $amount]) {`,
        `    \\App\\Models\\PayrollItemLine::create(['payroll_item_id' => $item->id, 'code' => $code, 'name' => $name, 'category' => $category, 'is_taxable' => $taxable, 'amount' => $amount]);`,
        `}`,
        `echo json_encode(['ok' => true]) . PHP_EOL;`,
    ].join('\n');

    runTinker(php);

    return {
        email,
        year,
        leaveTypeName,
        attachmentLeaveTypeName,
        paidDocumentNumber,
        draftDocumentNumber,
        paidPeriodMonth,
        nikMasked,
    };
}

/** Akun tanpa data karyawan, dan akun berkaryawan tanpa izin `ess`. */
export function createEssEdgeAccounts(token: string): EssAccounts {
    const unlinkedEmail = `ess-unlinked-${token.toLowerCase()}@perusahaan.contoh`;
    const noAccessEmail = `ess-noaccess-${token.toLowerCase()}@perusahaan.contoh`;

    const php = [
        `\\App\\Models\\User::factory()->create(['name' => 'Akun Tanpa Karyawan ${token}', 'email' => '${unlinkedEmail}']);`,
        `$user = \\App\\Models\\User::factory()->create(['name' => 'Akun Tanpa Izin ${token}', 'email' => '${noAccessEmail}']);`,
        `\\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => 'Akun Tanpa Izin ${token}', 'email' => '${noAccessEmail}']);`,
        `echo json_encode(['ok' => true]) . PHP_EOL;`,
    ].join('\n');

    runTinker(php);

    return { unlinkedEmail, noAccessEmail };
}

/** Karyawan ber-izin `ess` TANPA penempatan cabang (employment tanpa branch_id). */
export function createEssNoBranchAccount(token: string): string {
    const email = `ess-nobranch-${token.toLowerCase()}@perusahaan.contoh`;

    const php = [
        `$user = \\App\\Models\\User::factory()->create(['name' => 'Karyawan Tanpa Cabang ${token}', 'email' => '${email}']);`,
        `$employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => 'Karyawan Tanpa Cabang ${token}', 'email' => '${email}']);`,
        `\\App\\Models\\Employment::factory()->create(['employee_id' => $employee->id, 'is_current' => true, 'branch_id' => null]);`,
        `$permission = \\App\\Models\\Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Employee Self Service']);`,
        `$employee->permissions()->sync([$permission->id]);`,
        `echo json_encode(['ok' => true]) . PHP_EOL;`,
    ].join('\n');

    runTinker(php);

    return email;
}
