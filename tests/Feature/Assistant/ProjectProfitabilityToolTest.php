<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Project;
use App\Models\User;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ProjectProfitabilityTool;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\ToolRegistry;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

function projectToolRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(ProjectProfitabilityTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function projectToolUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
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
 * @param  array<string, mixed>  $args
 * @return array<string, mixed>
 */
function projectToolData(User $user, array $args = []): array
{
    return projectToolRegistry()->invoke('project_profitability', $user, $args)->data;
}

function projectToolAccount(string $code): Account
{
    return Account::query()
        ->where('coa_version_id', CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id'))
        ->where('code', $code)
        ->firstOrFail();
}

/**
 * Jurnal posted dua baris bertag proyek: sisi bertag pada akun beban (debit) atau pendapatan (kredit).
 */
function projectToolJournal(Project $project, string $expenseOrRevenueCode, string $counterCode, string $amount, bool $isRevenue, string $date = '2026-03-10'): void
{
    $tagged = ['project_id' => $project->id];
    $main = projectToolAccount($expenseOrRevenueCode)->id;
    $counter = projectToolAccount($counterCode)->id;

    app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'description' => 'Jurnal biaya dan pendapatan proyek',
        'status' => 'posted',
        'branch_id' => $project->branch_id,
        'lines' => $isRevenue
            ? [
                ['account_id' => $counter, 'debit' => $amount, 'credit' => '0.00'],
                [...$tagged, 'account_id' => $main, 'debit' => '0.00', 'credit' => $amount],
            ]
            : [
                [...$tagged, 'account_id' => $main, 'debit' => $amount, 'credit' => '0.00'],
                ['account_id' => $counter, 'debit' => '0.00', 'credit' => $amount],
            ],
    ]);
}

beforeEach(function (): void {
    $this->seed(CoaSeeder::class);
});

test('agregat BCMath exact: total kontrak, anggaran, biaya, pendapatan, margin, dan jumlah per status', function (): void {
    $branch = Branch::factory()->create();
    $active = Project::factory()->create(['branch_id' => $branch->id, 'status' => 'active', 'contract_value' => '20000000.10', 'budget_amount' => '10000000.05']);
    $done = Project::factory()->create(['branch_id' => $branch->id, 'status' => 'active', 'contract_value' => '5000000.20', 'budget_amount' => '3000000.10']);
    Project::factory()->create(['branch_id' => $branch->id, 'status' => 'active', 'contract_value' => '1000000.00', 'budget_amount' => '500000.00']);

    projectToolJournal($active, '52000', '11110', '1000000.10', false);
    projectToolJournal($done, '52000', '11110', '2000000.20', false);
    // Proyek ditutup setelah biaya tercatat (jurnal bertag ke proyek tertutup ditolak guard PR3a).
    $done->update(['status' => 'completed']);
    projectToolJournal($active, '41300', '11110', '4000000.40', true);

    $data = projectToolData(projectToolUser(['project_profitability_report'], $branch));
    $totals = $data['totals'];

    expect($data['branch_id'])->toBe($branch->id)
        ->and($totals['project_count'])->toBe(3)
        ->and($totals['contract_value'])->toBe('26000000.30')
        ->and($totals['budget_amount'])->toBe('13500000.15')
        ->and($totals['total_actual_cost'])->toBe('3000000.30')
        ->and($totals['actual_expense_cost'])->toBe('3000000.30')
        ->and($totals['actual_labor_cost'])->toBe('0.00')
        ->and($totals['recognized_revenue'])->toBe('4000000.40')
        ->and($totals['gross_margin'])->toBe('1000000.10')
        ->and($totals['gross_margin_percent'])->toBe('25.00')
        ->and($totals['budget_variance'])->toBe('10499999.85')
        ->and($data['by_status'])->toBe([
            ['status' => 'active', 'project_count' => 2],
            ['status' => 'completed', 'project_count' => 1],
        ]);

    $onlyActive = projectToolData(projectToolUser(['project_profitability_report'], $branch), ['status' => 'active']);
    expect($onlyActive['totals']['project_count'])->toBe(2)
        ->and($onlyActive['totals']['recognized_revenue'])->toBe('4000000.40')
        ->and($onlyActive['totals']['total_actual_cost'])->toBe('1000000.10');
});

test('rentang tanggal membatasi biaya dan pendapatan, margin persen null bila pendapatan nol', function (): void {
    $branch = Branch::factory()->create();
    $project = Project::factory()->create(['branch_id' => $branch->id, 'status' => 'active']);
    projectToolJournal($project, '52000', '11110', '700000.00', false, '2026-03-10');
    projectToolJournal($project, '52000', '11110', '300000.00', false, '2026-05-10');

    $user = projectToolUser(['project_profitability_report'], $branch);
    $march = projectToolData($user, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);

    expect($march['totals']['total_actual_cost'])->toBe('700000.00')
        ->and($march['totals']['gross_margin_percent'])->toBeNull()
        ->and($march['filters'])->toBe(['status' => null, 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
});

test('hasil kosong tetap valid dengan nol BCMath', function (): void {
    $branch = Branch::factory()->create();
    $data = projectToolData(projectToolUser(['project_profitability_report'], $branch));

    expect($data['totals']['project_count'])->toBe(0)
        ->and($data['totals']['contract_value'])->toBe('0.00')
        ->and($data['totals']['gross_margin'])->toBe('0.00')
        ->and($data['totals']['gross_margin_percent'])->toBeNull()
        ->and($data['by_status'])->toBe([]);
});

test('isolasi cabang ketat: data cabang lain tidak muncul dan branch_id lintas cabang ditolak 403', function (): void {
    $a = Branch::factory()->create();
    $b = Branch::factory()->create();
    Project::factory()->create(['branch_id' => $a->id, 'contract_value' => '3333333.33']);
    Project::factory()->create(['branch_id' => $b->id, 'contract_value' => '4444444.44']);

    $user = projectToolUser(['project_profitability_report'], $a);
    $json = json_encode(projectToolData($user));

    expect($json)->toContain('3333333.33')->not->toContain('4444444.44');

    try {
        projectToolData($user, ['branch_id' => $b->id]);
        test()->fail('Diharapkan 403.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)->and($exception->errorCode)->toBe('assistant.branch_forbidden');
    }

    $all = projectToolUser(['project_profitability_report', 'view_all_branches']);
    expect(projectToolData($all)['totals']['contract_value'])->toBe('7777777.77')
        ->and(projectToolData($all, ['branch_id' => $b->id])['totals']['contract_value'])->toBe('4444444.44');
});

test('isolasi perusahaan: user view_all_branches tidak melihat proyek perusahaan lain dan branch_id lintas perusahaan ditolak 403', function (): void {
    $own = Branch::factory()->create();
    $foreign = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    Project::factory()->create(['branch_id' => $own->id, 'company_id' => $own->company_id, 'contract_value' => '1000000.00']);
    Project::factory()->create(['branch_id' => $foreign->id, 'company_id' => $foreign->company_id, 'contract_value' => '9000000.00']);

    $user = projectToolUser(['project_profitability_report', 'view_all_branches'], $own);

    expect(projectToolData($user)['totals']['contract_value'])->toBe('1000000.00')
        ->and(fn () => projectToolData($user, ['branch_id' => $foreign->id]))->toThrow(ApiErrorException::class);
});

test('perusahaan aktif dihitung dari user: atribut request basi tidak bisa mengubah cakupan (anti singleton poisoning)', function (): void {
    $own = Branch::factory()->create();
    $foreign = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    Project::factory()->create(['branch_id' => $own->id, 'company_id' => $own->company_id, 'contract_value' => '1000000.00']);
    Project::factory()->create(['branch_id' => $foreign->id, 'company_id' => $foreign->company_id, 'contract_value' => '9000000.00']);

    $superUser = projectToolUser(['project_profitability_report', 'view_all_branches', 'view_all_companies'], $own);
    $plainUser = projectToolUser(['project_profitability_report', 'view_all_branches'], $own);

    request()->attributes->set(CompanyScopeResolver::ATTRIBUTE, (int) $foreign->company_id);

    try {
        expect(projectToolData($superUser)['totals']['contract_value'])->toBe('1000000.00')
            ->and(projectToolData($plainUser)['totals']['contract_value'])->toBe('1000000.00');
    } finally {
        request()->attributes->remove(CompanyScopeResolver::ATTRIBUTE);
    }
});

test('panggilan hanya-date_to tanpa date_from berhasil', function (): void {
    $branch = Branch::factory()->create();
    Project::factory()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'contract_value' => '5000000.00']);

    $data = projectToolData(projectToolUser(['project_profitability_report'], $branch), ['date_to' => '2026-03-31']);

    expect($data['filters'])->toBe(['status' => null, 'date_from' => null, 'date_to' => '2026-03-31'])
        ->and($data['totals']['contract_value'])->toBe('5000000.00');
});

test('RBAC: tanpa izin project_profitability_report atau tanpa employee ditolak, izin project saja tidak cukup', function (): void {
    $branch = Branch::factory()->create();

    expect(fn () => projectToolData(projectToolUser([], $branch)))->toThrow(ApiErrorException::class);
    expect(fn () => projectToolData(projectToolUser(['project'], $branch)))->toThrow(ApiErrorException::class);
    expect(fn () => projectToolData(User::factory()->create()))->toThrow(ApiErrorException::class);

    expect(collect(app(ToolRegistry::class)->toolsForUser(projectToolUser(['project'], $branch)))->pluck('function.name')->all())
        ->not->toContain('project_profitability');
    expect(collect(app(ToolRegistry::class)->toolsForUser(projectToolUser(['project_profitability_report'], $branch)))->pluck('function.name')->all())
        ->toContain('project_profitability');
});

test('input tidak valid ditolak 422 tanpa 500', function (array $args): void {
    $user = projectToolUser(['project_profitability_report'], Branch::factory()->create());

    expect(fn () => projectToolData($user, $args))->toThrow(ValidationException::class);
})->with([
    'status tidak dikenal' => [['status' => 'abc']],
    'status array' => [['status' => ['active']]],
    'tanggal bukan format' => [['date_from' => '01-03-2026']],
    'tanggal mustahil' => [['date_from' => '2026-02-31']],
    'tanggal array' => [['date_to' => ['2026-03-01']]],
    'rentang terbalik' => [['date_from' => '2026-05-01', 'date_to' => '2026-04-01']],
    'branch_id nol' => [['branch_id' => 0]],
    'branch_id boolean' => [['branch_id' => true]],
    'branch_id array' => [['branch_id' => [1]]],
    'argumen tak dikenal' => [['customer_id' => 1]],
]);

test('skema ketat, scope cabang, dan registrasi tool', function (): void {
    $tool = app(ProjectProfitabilityTool::class);

    expect($tool->name())->toBe('project_profitability')
        ->and($tool->scopeMode())->toBe('branch')
        ->and($tool->permissionsAny())->toBe(['project_profitability_report'])
        ->and($tool->inputSchema()['additionalProperties'])->toBeFalse()
        ->and(array_keys($tool->inputSchema()['properties']))->toBe(['status', 'date_from', 'date_to', 'branch_id'])
        ->and(app(ToolRegistry::class)->get('project_profitability'))->not->toBeNull();
});

test('output tidak memuat PII: nomor/nama proyek, pelanggan, karyawan', function (): void {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['name' => 'PT Maju Bersama Sentosa']);
    $project = Project::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'project_number' => 'PRJ-2026-7777',
        'name' => 'Implementasi Gudang Pelanggan Rahasia',
        'status' => 'active',
    ]);
    projectToolJournal($project, '52000', '11110', '900000.00', false);

    $data = projectToolData(projectToolUser(['project_profitability_report'], $branch));
    $json = json_encode($data);

    foreach (['PRJ-2026-7777', 'Implementasi', 'Rahasia', 'Maju Bersama', 'customer', 'project_number', 'ulid', 'employee', 'name'] as $forbidden) {
        expect($json)->not->toContain($forbidden);
    }

    expect(array_keys($data))->toBe(['branch_id', 'filters', 'by_status', 'totals'])
        ->and(array_keys($data['totals']))->toBe([
            'project_count', 'contract_value', 'budget_amount', 'actual_labor_cost', 'actual_expense_cost',
            'total_actual_cost', 'recognized_revenue', 'billed_revenue', 'gross_margin', 'gross_margin_percent', 'budget_variance',
        ]);
});

test('ReportLinkCatalog memuat tautan proyek dengan izin yang tepat', function (): void {
    $branch = Branch::factory()->create();
    $catalog = app(ReportLinkCatalog::class);
    $full = projectToolUser(['project_profitability_report', 'project', 'project_timesheet'], $branch);

    expect($catalog->buildLink($full, 'project-profitability', ['status' => 'active', 'foo' => 'bar']))->toBe('/reports/project-profitability?status=active')
        ->and($catalog->buildLink($full, 'projects'))->toBe('/projects')
        ->and($catalog->buildLink($full, 'project-timesheets'))->toBe('/projects/timesheets')
        ->and($catalog->buildLink(projectToolUser(['project'], $branch), 'project-profitability'))->toBeNull()
        ->and($catalog->buildLink(projectToolUser([], $branch), 'projects'))->toBeNull();
});

test('selector memilih project_profitability dari kata kunci dan konteks halaman, dengan batas tool', function (string $question, ?string $page): void {
    $definitions = array_map(fn (string $name): array => [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ], [
        'report_link', 'search_user_guide', 'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary',
        'asset_lookup', 'purchase_order_status', 'project_profitability',
    ]);

    $selected = (new ContextualToolSelector)->select($definitions, $question, $page);
    $names = array_column(array_column($selected, 'function'), 'name');

    expect($names)->toContain('project_profitability')
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
})->with([
    'profitability EN' => ['show project profitability and margin', null],
    'profitabilitas ID' => ['bagaimana profitabilitas proyek kita', null],
    'halaman projects' => ['halo', '/projects/timesheets'],
    'halaman laporan' => ['halo', '/reports/project-profitability'],
]);
