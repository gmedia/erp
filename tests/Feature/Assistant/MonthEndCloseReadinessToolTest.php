<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\User;
use App\Providers\AssistantServiceProvider;
use App\Services\Assistant\AssistantStatusService;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\MonthEndCloseReadinessTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

afterEach(function () {
    Carbon::setTestNow();
    App::setLocale((string) config('app.locale'));
});

/**
 * @param  list<string>  $permissions
 */
function mecrUser(Company $company, ?Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id,
        $permissions,
    );

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

function mecrBranch(Company $company, string $name = 'Cabang'): Branch
{
    return Branch::factory()->create(['company_id' => $company->id, 'name' => $name]);
}

function mecrFiscalYear(string $status = 'open', string $start = '2026-01-01', string $end = '2026-12-31'): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => 'FY-' . $start,
        'start_date' => $start,
        'end_date' => $end,
        'status' => $status,
    ]);
}

function mecrJournal(Company $company, ?Branch $branch, string $status = 'draft', string $date = '2026-01-15'): JournalEntry
{
    return JournalEntry::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'entry_date' => $date,
        'status' => $status,
    ]);
}

function mecrClosing(Company $company, FiscalYear $fiscalYear, string $status = 'draft', int $year = 2026, int $month = 1): PeriodClosing
{
    return PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'period_year' => $year,
        'period_month' => $month,
        'closing_type' => 'monthly',
        'status' => $status,
        'retained_earnings_account_id' => null,
    ]);
}

/**
 * @param  array<string, mixed>  $args
 * @return array<string, mixed>
 */
function mecrInvoke(User $user, array $args = []): array
{
    return app(ToolRegistry::class)->invoke('month_end_close_readiness', $user, $args)->data;
}

test('tool terdaftar di F1_TOOLS, registry, dan ContextualToolSelector', function () {
    $registry = app(ToolRegistry::class);
    $tool = $registry->get('month_end_close_readiness');

    expect(AssistantServiceProvider::F1_TOOLS)->toContain(MonthEndCloseReadinessTool::class)
        ->and($tool)->toBeInstanceOf(MonthEndCloseReadinessTool::class)
        ->and($tool?->inputSchema()['additionalProperties'])->toBeFalse()
        ->and($tool?->permissionsAny())->toContain('period_closing', 'journal_entry', 'business_health_check.view')
        ->and($tool?->scopeMode())->toBe('branch');

    $definitions = [['type' => 'function', 'function' => ['name' => 'month_end_close_readiness', 'description' => 'x', 'parameters' => []]]];
    $selector = new ContextualToolSelector;
    $names = fn (array $selected): array => array_column(array_column($selected, 'function'), 'name');

    expect($names($selector->select($definitions, 'kesiapan tutup buku bulan ini')))->toContain('month_end_close_readiness')
        ->and($names($selector->select($definitions, 'bagaimana caranya', '/period-closings')))->toContain('month_end_close_readiness');
});

test('RBAC: user tanpa izin atau tanpa employee ditolak 403 dan tool tidak terlihat', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $user = mecrUser($company, $branch, []);
    $registry = app(ToolRegistry::class);

    expect(fn () => $registry->invoke('month_end_close_readiness', $user, ['period' => '2026-01']))
        ->toThrow(ApiErrorException::class)
        ->and(collect($registry->toolsForUser($user))->pluck('function.name')->all())
        ->not->toContain('month_end_close_readiness');

    $withoutEmployee = User::factory()->create();

    expect(fn () => $registry->invoke('month_end_close_readiness', $withoutEmployee, ['period' => '2026-01']))
        ->toThrow(ApiErrorException::class);
});

test('RBAC: salah satu izin period_closing, journal_entry, atau business_health_check.view cukup', function (string $permission) {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $user = mecrUser($company, $branch, [$permission]);

    expect(mecrInvoke($user, ['period' => '2026-01']))->toHaveKey('ready_to_close');
})->with(['period_closing', 'journal_entry', 'business_health_check.view']);

test('fail-closed bila konteks perusahaan tidak dapat di-resolve', function () {
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $permission = Permission::firstOrCreate(['name' => 'period_closing'], ['display_name' => 'Period Closing']);
    $employee->permissions()->attach($permission->id);

    expect(fn () => mecrInvoke($user->refresh(), ['period' => '2026-01']))->toThrow(ApiErrorException::class);
});

test('default periode bulan sebelumnya dan draft jurnal memblokir kesiapan', function () {
    Carbon::setTestNow('2026-02-10 10:00:00');
    App::setLocale('id');

    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $fiscalYear = mecrFiscalYear();
    mecrClosing($company, $fiscalYear, 'draft', 2026, 1);
    mecrJournal($company, $branch, 'draft', '2026-01-05');
    mecrJournal($company, $branch, 'draft', '2026-01-20');
    mecrJournal($company, $branch, 'posted', '2026-01-10');
    mecrJournal($company, $branch, 'draft', '2026-02-01');

    $user = mecrUser($company, $branch, ['period_closing']);
    $data = mecrInvoke($user);

    expect($data['period'])->toBe('2026-01')
        ->and($data['period_start'])->toBe('2026-01-01')
        ->and($data['period_end'])->toBe('2026-01-31')
        ->and($data['branch_id'])->toBe($branch->id)
        ->and($data['fiscal_year']['status'])->toBe('open')
        ->and($data['fiscal_year']['is_open'])->toBeTrue()
        ->and($data['draft_journal_entries'])->toBe(2)
        ->and($data['posted_journal_entries'])->toBe(1)
        ->and($data['journal_entries'])->toBe(['draft' => 2, 'posted' => 1])
        ->and($data['period_closings']['status'])->toBe('open')
        ->and($data['period_closings']['is_closed'])->toBeFalse()
        ->and($data['period_closings']['draft_count'])->toBe(1)
        ->and($data['period_closings']['has_open_rows'])->toBeTrue()
        ->and($data['ready_to_close'])->toBeFalse()
        ->and(collect($data['blockers'])->pluck('code')->all())->toContain('draft_journal_entries')
        ->and($data['blockers'][0]['message'])->toContain('2 jurnal');

    expect(mecrInvoke($user, ['period' => '   '])['period'])->toBe('2026-01');
});

test('ready_to_close true saat tidak ada draft dan periode belum ditutup', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    mecrFiscalYear();
    mecrJournal($company, $branch, 'posted', '2026-01-10');
    mecrJournal($company, $branch, 'void', '2026-01-11');

    $user = mecrUser($company, $branch, ['journal_entry']);
    $data = mecrInvoke($user, ['period' => '2026-01']);

    expect($data['draft_journal_entries'])->toBe(0)
        ->and($data['posted_journal_entries'])->toBe(1)
        ->and($data['period_closings']['status'])->toBe('open')
        ->and($data['period_closings']['is_closed'])->toBeFalse()
        ->and($data['ready_to_close'])->toBeTrue()
        ->and($data['blockers'])->toBe([]);
});

test('baris period_closings reopened dicatat dan periode tertutup dilaporkan jelas', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $fiscalYear = mecrFiscalYear();
    $closing = mecrClosing($company, $fiscalYear, 'reopened', 2026, 1);
    $user = mecrUser($company, $branch, ['period_closing']);

    $reopened = mecrInvoke($user, ['period' => '2026-01']);

    expect($reopened['period_closings']['status'])->toBe('reopened')
        ->and($reopened['period_closings']['reopened_count'])->toBe(1)
        ->and($reopened['period_closings']['has_reopened_rows'])->toBeTrue()
        ->and($reopened['period_closings']['is_closed'])->toBeFalse()
        ->and($reopened['ready_to_close'])->toBeTrue();

    $closing->update(['status' => 'closed', 'closed_at' => now()]);

    $closed = mecrInvoke($user, ['period' => '2026-01']);

    expect($closed['period_closings']['status'])->toBe('closed')
        ->and($closed['period_closings']['is_closed'])->toBeTrue()
        ->and($closed['period_closings']['closed_count'])->toBe(1)
        ->and($closed['ready_to_close'])->toBeFalse()
        ->and(collect($closed['blockers'])->pluck('code')->all())->toContain('period_already_closed');
});

test('isolasi perusahaan dan cabang: data perusahaan atau cabang lain tidak bocor', function () {
    $companyA = Company::factory()->create(['is_default' => true]);
    $companyB = Company::factory()->create();
    $branchA1 = mecrBranch($companyA, 'Cabang A1');
    $branchA2 = mecrBranch($companyA, 'Cabang A2');
    $branchB1 = mecrBranch($companyB, 'Cabang B1');
    $fiscalYear = mecrFiscalYear();

    mecrClosing($companyB, $fiscalYear, 'closed', 2026, 1);
    mecrJournal($companyB, $branchB1, 'draft', '2026-01-10');
    mecrJournal($companyB, $branchB1, 'draft', '2026-01-11');
    mecrJournal($companyA, $branchA2, 'draft', '2026-01-12');
    mecrJournal($companyA, $branchA1, 'draft', '2026-01-13');

    $allA = mecrUser($companyA, $branchA1, ['period_closing', 'view_all_branches']);
    $dataA = mecrInvoke($allA, ['period' => '2026-01']);

    expect($dataA['draft_journal_entries'])->toBe(2)
        ->and($dataA['period_closings']['is_closed'])->toBeFalse()
        ->and($dataA['period_closings']['closed_count'])->toBe(0);

    $boundA1 = mecrUser($companyA, $branchA1, ['period_closing']);
    $dataBound = mecrInvoke($boundA1, ['period' => '2026-01']);

    expect($dataBound['branch_id'])->toBe($branchA1->id)
        ->and($dataBound['draft_journal_entries'])->toBe(1);

    expect(fn () => mecrInvoke($boundA1, ['period' => '2026-01', 'branch_id' => $branchA2->id]))
        ->toThrow(ApiErrorException::class)
        ->and(fn () => mecrInvoke($boundA1, ['period' => '2026-01', 'branch_id' => $branchB1->id]))
        ->toThrow(ApiErrorException::class)
        ->and(fn () => mecrInvoke($allA, ['period' => '2026-01', 'branch_id' => $branchB1->id]))
        ->toThrow(ApiErrorException::class);
});

test('fiscal year tidak ada atau tidak open menjadi blocker', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $user = mecrUser($company, $branch, ['period_closing']);

    $missing = mecrInvoke($user, ['period' => '2026-01']);

    expect($missing['fiscal_year'])->toBeNull()
        ->and($missing['ready_to_close'])->toBeFalse()
        ->and(collect($missing['blockers'])->pluck('code')->all())->toContain('fiscal_year_missing');

    mecrFiscalYear('closed');

    $closed = mecrInvoke($user, ['period' => '2026-01']);

    expect($closed['fiscal_year']['status'])->toBe('closed')
        ->and($closed['fiscal_year']['is_open'])->toBeFalse()
        ->and($closed['ready_to_close'])->toBeFalse()
        ->and(collect($closed['blockers'])->pluck('code')->all())->toContain('fiscal_year_not_open');
});

test('validasi period dan branch_id menolak input tidak valid', function (string $period) {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $user = mecrUser($company, $branch, ['period_closing']);

    expect(fn () => mecrInvoke($user, ['period' => $period]))->toThrow(ValidationException::class);
})->with(['2026-13', '2026-00', '2026-1', 'not-a-period', '1999-12', '2101-01']);

test('branch_id nol ditolak', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $user = mecrUser($company, $branch, ['period_closing']);

    expect(fn () => mecrInvoke($user, ['period' => '2026-01', 'branch_id' => 0]))
        ->toThrow(ValidationException::class);
});

test('suggested prompts: briefing tutup buku dan digest kas/aging mengikuti izin', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = mecrBranch($company);
    $without = mecrUser($company, $branch, []);
    $withClose = mecrUser($company, $branch, ['period_closing']);
    $withAging = mecrUser($company, $branch, ['aging_dashboard']);
    $service = app(AssistantStatusService::class);
    $keys = fn (User $user, string $locale = 'id'): array => array_column($service->forUser($user, $locale)['suggested_prompts'], 'key');

    expect($keys($without))->not->toContain('month_end_close_readiness', 'executive_cash_aging_digest')
        ->and($keys($withClose))->toContain('month_end_close_readiness')->not->toContain('executive_cash_aging_digest')
        ->and($keys($withAging))->toContain('executive_cash_aging_digest')->not->toContain('month_end_close_readiness');

    $idPrompts = collect($service->forUser($withClose, 'id')['suggested_prompts'])->keyBy('key');
    $enPrompts = collect($service->forUser($withClose, 'en')['suggested_prompts'])->keyBy('key');

    expect($idPrompts['month_end_close_readiness']['label'])->toContain('kesiapan tutup buku')
        ->and($enPrompts['month_end_close_readiness']['label'])->toContain('month-end close readiness');

    $definitions = app(ToolRegistry::class)->toolsForUser($withClose);
    $selected = (new ContextualToolSelector)->select($definitions, $enPrompts['month_end_close_readiness']['label']);
    $names = array_column(array_column($selected, 'function'), 'name');

    expect($names)->toContain('month_end_close_readiness');
});
