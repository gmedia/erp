<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\User;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\PayrollSummaryTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

function payrollToolRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(PayrollSummaryTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function payrollToolUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $employee->permissions()->sync(array_map(
        fn (string $name): int => Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id,
        $permissions,
    ));

    return $user->refresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function payrollToolRun(Branch $branch, array $overrides = []): PayrollRun
{
    return PayrollRun::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'period_year' => 2026,
        'period_month' => 3,
        'run_type' => PayrollRun::TYPE_REGULAR,
        'status' => PayrollRun::STATUS_APPROVED,
        'employee_count' => 2,
        'total_gross' => '20000000.10',
        'total_tax_pph21' => '500000.05',
        'total_bpjs_employer' => '900000.20',
        'total_bpjs_employee' => '400000.30',
        'total_net_pay' => '18000000.40',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $args
 * @return array<string, mixed>
 */
function payrollToolData(User $user, array $args = []): array
{
    return payrollToolRegistry()->invoke('payroll_summary', $user, $args)->data;
}

test('agregat BCMath exact per periode, status, dan jenis run', function (): void {
    $branch = Branch::factory()->create();
    payrollToolRun($branch);
    payrollToolRun($branch, ['run_type' => PayrollRun::TYPE_BONUS, 'total_gross' => '10000000.20', 'total_tax_pph21' => '100000.10', 'employee_count' => 1]);
    payrollToolRun($branch, ['run_type' => PayrollRun::TYPE_THR, 'status' => PayrollRun::STATUS_PAID, 'total_gross' => '5000000.00']);
    payrollToolRun($branch, ['period_month' => 4, 'total_gross' => '1.00']);
    payrollToolRun($branch, ['period_year' => 2025, 'total_gross' => '999999.00']);

    $user = payrollToolUser(['hr_payroll'], $branch);
    $data = payrollToolData($user, ['year' => 2026, 'month' => 3]);

    expect($data['run_count'])->toBe(3)
        ->and($data['branch_id'])->toBe($branch->id)
        ->and($data['totals']['employee_count'])->toBe(5)
        ->and($data['totals']['total_gross'])->toBe('35000000.30')
        ->and($data['totals']['total_tax_pph21'])->toBe('1100000.20')
        ->and($data['totals']['total_bpjs_employer'])->toBe('2700000.60')
        ->and($data['totals']['total_bpjs_employee'])->toBe('1200000.90')
        ->and($data['totals']['total_net_pay'])->toBe('54000001.20')
        ->and($data['by_period'])->toHaveCount(3);

    $regular = collect($data['by_period'])->firstWhere('run_type', 'regular');
    expect($regular['run_count'])->toBe(1)
        ->and($regular['status'])->toBe('approved')
        ->and($regular['total_gross'])->toBe('20000000.10');

    $bonus = collect($data['by_period'])->firstWhere('run_type', 'bonus');
    expect($bonus['employee_count'])->toBe(1)->and($bonus['total_tax_pph21'])->toBe('100000.10');

    $year = payrollToolData($user, ['year' => 2026]);
    expect($year['run_count'])->toBe(4)->and($year['period']['month'])->toBeNull();

    $thr = payrollToolData($user, ['year' => 2026, 'run_type' => 'thr']);
    expect($thr['run_count'])->toBe(1)->and($thr['run_type'])->toBe('thr');
});

test('total dan run_count mengecualikan run reversed/cancelled sehingga run pengganti tidak menggandakan total', function (): void {
    $branch = Branch::factory()->create();
    payrollToolRun($branch, ['status' => PayrollRun::STATUS_REVERSED, 'total_gross' => '20000000.10']);
    payrollToolRun($branch, ['status' => PayrollRun::STATUS_CANCELLED, 'run_type' => PayrollRun::TYPE_BONUS, 'total_gross' => '7000000.00']);
    payrollToolRun($branch, ['status' => PayrollRun::STATUS_PAID, 'total_gross' => '20000000.10', 'employee_count' => 2]);

    $data = payrollToolData(payrollToolUser(['hr_payroll'], $branch), ['year' => 2026, 'month' => 3]);

    expect($data['run_count'])->toBe(1)
        ->and($data['totals']['employee_count'])->toBe(2)
        ->and($data['totals']['total_gross'])->toBe('20000000.10')
        ->and($data['totals']['total_tax_pph21'])->toBe('500000.05')
        ->and($data['totals']['total_net_pay'])->toBe('18000000.40')
        ->and($data['by_period'])->toHaveCount(3)
        ->and(collect($data['by_period'])->pluck('status')->sort()->values()->all())->toBe(['cancelled', 'paid', 'reversed']);
});

test('tahun default tahun berjalan dan hasil kosong tetap valid', function (): void {
    $branch = Branch::factory()->create();
    $data = payrollToolData(payrollToolUser(['hr_payroll'], $branch));

    expect($data['period']['year'])->toBe((int) now()->year)
        ->and($data['run_count'])->toBe(0)
        ->and($data['totals']['total_gross'])->toBe('0.00')
        ->and($data['by_period'])->toBe([]);
});

test('isolasi cabang ketat: data cabang lain tidak muncul dan branch_id lintas cabang ditolak 403', function (): void {
    $a = Branch::factory()->create();
    $b = Branch::factory()->create();
    payrollToolRun($a, ['total_gross' => '3333333.33']);
    payrollToolRun($b, ['total_gross' => '4444444.44']);

    $user = payrollToolUser(['hr_payroll'], $a);
    $json = json_encode(payrollToolData($user, ['year' => 2026]));

    expect($json)->toContain('3333333.33')->not->toContain('4444444.44');

    try {
        payrollToolData($user, ['year' => 2026, 'branch_id' => $b->id]);
        test()->fail('Diharapkan 403.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)->and($exception->errorCode)->toBe('assistant.branch_forbidden');
    }

    $all = payrollToolUser(['hr_payroll', 'view_all_branches']);
    expect(payrollToolData($all, ['year' => 2026])['totals']['total_gross'])->toBe('7777777.77')
        ->and(payrollToolData($all, ['year' => 2026, 'branch_id' => $b->id])['totals']['total_gross'])->toBe('4444444.44');
});

test('tanpa izin hr_payroll atau tanpa employee ditolak 403', function (): void {
    $branch = Branch::factory()->create();

    expect(fn () => payrollToolData(payrollToolUser([], $branch)))->toThrow(ApiErrorException::class);
    expect(fn () => payrollToolData(User::factory()->create()))->toThrow(ApiErrorException::class);
});

test('input tidak valid ditolak 422 tanpa 500', function (array $args): void {
    $user = payrollToolUser(['hr_payroll'], Branch::factory()->create());

    expect(fn () => payrollToolData($user, $args))->toThrow(ValidationException::class);
})->with([
    'month 13' => [['month' => 13]],
    'month 0' => [['month' => 0]],
    'year terlalu kecil' => [['year' => 1999]],
    'year terlalu besar' => [['year' => 2101]],
    'year boolean' => [['year' => true]],
    'month array' => [['month' => [1]]],
    'run_type tidak dikenal' => [['run_type' => 'abc']],
    'run_type array' => [['run_type' => ['regular']]],
    'branch_id nol' => [['branch_id' => 0]],
    'branch_id boolean' => [['branch_id' => true]],
    'branch_id array' => [['branch_id' => [1]]],
    'argumen tak dikenal' => [['employee_id' => 1]],
]);

test('skema ketat dan scope cabang terdaftar', function (): void {
    $tool = app(PayrollSummaryTool::class);

    expect($tool->name())->toBe('payroll_summary')
        ->and($tool->scopeMode())->toBe('branch')
        ->and($tool->permissionsAny())->toBe(['hr_payroll'])
        ->and($tool->inputSchema()['additionalProperties'])->toBeFalse()
        ->and(array_keys($tool->inputSchema()['properties']))->toBe(['year', 'month', 'run_type', 'branch_id'])
        ->and(app(ToolRegistry::class)->get('payroll_summary'))->not->toBeNull();
});

test('output tidak memuat PII atau gaji individu', function (): void {
    $branch = Branch::factory()->create();
    $run = payrollToolRun($branch);
    $employee = Employee::factory()->create(['name' => 'Rahmat Hidayat']);
    PayrollItem::factory()->create([
        'payroll_run_id' => $run->id,
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'nik_masked' => '************6789',
        'npwp_masked' => '************4321',
        'bank_account_holder' => 'Rahmat Hidayat',
        'bank_account_last4' => '8899',
        'base_salary' => '7654321.00',
        'gross_income' => '7654321.00',
        'bpjs_jht_employee' => '153086.42',
        'net_pay' => '7123456.00',
    ]);

    $json = json_encode(payrollToolData(payrollToolUser(['hr_payroll'], $branch), ['year' => 2026, 'month' => 3]));

    foreach (['Rahmat', 'Hidayat', '6789', '4321', '8899', '7654321', '153086', '7123456', 'nik', 'npwp', 'bank', 'employee_id', 'name'] as $forbidden) {
        expect($json)->not->toContain($forbidden);
    }

    $keys = array_keys(payrollToolData(payrollToolUser(['hr_payroll'], $branch)));
    expect($keys)->toBe(['period', 'branch_id', 'run_type', 'run_count', 'totals', 'by_period']);
});

test('selector memilih payroll_summary dari kata kunci dan konteks halaman, dengan batas tool', function (string $question, ?string $page): void {
    $definitions = array_map(fn (string $name): array => [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ], [
        'report_link', 'search_user_guide', 'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary',
        'asset_lookup', 'purchase_order_status', 'payroll_summary',
    ]);

    $selected = (new ContextualToolSelector)->select($definitions, $question, $page);
    $names = array_column(array_column($selected, 'function'), 'name');

    expect($names)->toContain('payroll_summary')
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
})->with([
    'payroll EN' => ['show payroll totals this month', null],
    'penggajian ID' => ['ringkasan penggajian bulan ini', null],
    'gaji ID' => ['berapa total gaji maret', null],
    'halaman payroll-runs' => ['halo', '/payroll-runs'],
]);
