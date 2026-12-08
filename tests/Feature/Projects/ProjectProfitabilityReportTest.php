<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employment;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\User;
use App\Support\ExportStorage;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('projects');

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $this->branch = Branch::factory()->create();
});

function prAccount(string $code): Account
{
    return Account::query()
        ->where('coa_version_id', CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id'))
        ->where('code', $code)
        ->firstOrFail();
}

/**
 * @param  list<string>  $permissions
 */
function prUser(Branch $branch, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $user;
}

function prPostTagged(Project $project, string $accountCode, string $amount, bool $revenue, string $date = '2026-03-10'): void
{
    $tagged = ['project_id' => $project->id, 'account_id' => prAccount($accountCode)->id];
    $bank = ['account_id' => prAccount('11110')->id];

    app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'description' => 'Jurnal proyek',
        'status' => 'posted',
        'branch_id' => $project->branch_id,
        'lines' => $revenue
            ? [[...$bank, 'debit' => $amount, 'credit' => '0.00'], [...$tagged, 'debit' => '0.00', 'credit' => $amount]]
            : [[...$tagged, 'debit' => $amount, 'credit' => '0.00'], [...$bank, 'debit' => '0.00', 'credit' => $amount]],
    ]);
}

// --- Ringkasan laporan ------------------------------------------------------
test('ringkasan laporan menjumlahkan SELURUH hasil filter, bukan hanya halaman aktif', function () {
    $projects = collect([
        Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '10000000.10', 'budget_amount' => '6000000.05', 'status' => 'active']),
        Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '20000000.20', 'budget_amount' => '9000000.10', 'status' => 'active']),
        Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '5000000.05', 'budget_amount' => '2000000.00', 'status' => 'completed']),
    ]);
    prPostTagged($projects[0], '52000', '1000000.10', false);
    prPostTagged($projects[1], '52000', '2000000.20', false);
    prPostTagged($projects[0], '41300', '4000000.40', true);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    $response = getJson('/api/reports/project-profitability?per_page=1')->assertOk();
    $totals = $response->json('summary.totals');

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('meta.total'))->toBe(3)
        ->and($totals['project_count'])->toBe(3)
        ->and($totals['contract_value'])->toBe('35000000.35')
        ->and($totals['budget_amount'])->toBe('17000000.15')
        ->and($totals['total_actual_cost'])->toBe('3000000.30')
        ->and($totals['recognized_revenue'])->toBe('4000000.40')
        ->and($totals['gross_margin'])->toBe('1000000.10')
        ->and($totals['gross_margin_percent'])->toBe('25.00')
        ->and($totals['budget_variance'])->toBe('13999999.85');

    $active = getJson('/api/reports/project-profitability?status=active&per_page=1')->assertOk();
    expect($active->json('summary.totals.project_count'))->toBe(2)
        ->and($active->json('summary.totals.contract_value'))->toBe('30000000.30');
});

test('filter pelanggan dan pencarian ikut membatasi ringkasan', function () {
    $customer = Customer::factory()->create();
    $mine = Project::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $customer->id, 'contract_value' => '7000000.00', 'project_number' => 'PRJ-2026-8801']);
    Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '9000000.00']);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    getJson("/api/reports/project-profitability?customer_id={$customer->id}")->assertOk()
        ->assertJsonPath('summary.totals.project_count', 1)
        ->assertJsonPath('summary.totals.contract_value', '7000000.00');

    getJson('/api/reports/project-profitability?search=' . urlencode($mine->project_number))->assertOk()
        ->assertJsonPath('summary.totals.project_count', 1);
});

test('isolasi cabang: ringkasan tidak memuat proyek cabang lain dan branch_id lintas cabang diabaikan', function () {
    $other = Branch::factory()->create();
    Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '3000000.00']);
    Project::factory()->create(['branch_id' => $other->id, 'contract_value' => '4000000.00']);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    getJson('/api/reports/project-profitability')->assertOk()
        ->assertJsonPath('summary.totals.contract_value', '3000000.00')
        ->assertJsonPath('summary.totals.project_count', 1);

    // Resolver non-strict memaksa user terikat cabang ke cabangnya sendiri; permintaan cabang lain tidak membocorkan data.
    getJson("/api/reports/project-profitability?branch_id={$other->id}")->assertOk()
        ->assertJsonPath('summary.totals.contract_value', '3000000.00')
        ->assertJsonPath('summary.totals.project_count', 1);
});

test('RBAC: daftar, ringkasan, dan ekspor wajib izin project_profitability_report', function () {
    Sanctum::actingAs(prUser($this->branch, ['project']), ['*']);

    getJson('/api/reports/project-profitability')->assertForbidden();
    postJson('/api/reports/project-profitability/export', [])->assertForbidden();
});

// --- Ekspor -----------------------------------------------------------------
test('ekspor xlsx dan csv mengembalikan url + filename dan berkas tersimpan', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    prPostTagged($project, '52000', '500000.00', false);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    foreach (['xlsx', 'csv'] as $format) {
        $response = postJson('/api/reports/project-profitability/export', ['format' => $format])->assertOk();

        expect($response->json('filename'))->toStartWith('project_profitability_report_')->toEndWith(".{$format}")
            ->and(ExportStorage::disk()->exists('exports/' . $response->json('filename')))->toBeTrue();
    }
});

test('ekspor csv memuat baris proyek dengan nominal identik dan hanya cabang sendiri', function () {
    $other = Branch::factory()->create();
    $mine = Project::factory()->create(['branch_id' => $this->branch->id, 'project_number' => 'PRJ-2026-7101', 'contract_value' => '12000000.00']);
    Project::factory()->create(['branch_id' => $other->id, 'project_number' => 'PRJ-2026-7102']);
    prPostTagged($mine, '52000', '900000.00', false);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    $filename = postJson('/api/reports/project-profitability/export', ['format' => 'csv'])->assertOk()->json('filename');
    $csv = (string) ExportStorage::disk()->get('exports/' . $filename);

    expect($csv)->toContain('PRJ-2026-7101')
        ->and($csv)->not->toContain('PRJ-2026-7102')
        ->and($csv)->toContain('900,000.00');
});

test('ekspor menerima customer_id string numerik dari body JSON dan memfilter pelanggan', function () {
    $customer = Customer::factory()->create();
    Project::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $customer->id, 'project_number' => 'PRJ-2026-7201']);
    Project::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => Customer::factory()->create()->id, 'project_number' => 'PRJ-2026-7202']);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    $filename = postJson('/api/reports/project-profitability/export', ['format' => 'csv', 'customer_id' => (string) $customer->id])
        ->assertOk()->json('filename');
    $csv = (string) ExportStorage::disk()->get('exports/' . $filename);

    expect($csv)->toContain('PRJ-2026-7201')->and($csv)->not->toContain('PRJ-2026-7202');
});

test('ekspor menerapkan branch_id dari body POST dan menolak cabang perusahaan lain dengan 403', function () {
    $second = Branch::factory()->create(['company_id' => $this->branch->company_id]);
    $foreign = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    Project::factory()->create(['branch_id' => $this->branch->id, 'company_id' => $this->branch->company_id, 'project_number' => 'PRJ-2026-7301']);
    Project::factory()->create(['branch_id' => $second->id, 'company_id' => $second->company_id, 'project_number' => 'PRJ-2026-7302']);

    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report', 'view_all_branches']), ['*']);

    $filename = postJson('/api/reports/project-profitability/export', ['format' => 'csv', 'branch_id' => $second->id])
        ->assertOk()->json('filename');
    $csv = (string) ExportStorage::disk()->get('exports/' . $filename);

    expect($csv)->toContain('PRJ-2026-7302')->and($csv)->not->toContain('PRJ-2026-7301');

    postJson('/api/reports/project-profitability/export', ['format' => 'csv', 'branch_id' => $foreign->id])->assertForbidden();
});

test('ekspor menolak filter tidak valid tanpa HTTP 500', function (array $payload) {
    Sanctum::actingAs(prUser($this->branch, ['project_profitability_report']), ['*']);

    postJson('/api/reports/project-profitability/export', $payload)->assertUnprocessable();
})->with([
    'format tidak dikenal' => [['format' => 'pdf']],
    'status tidak dikenal' => [['status' => 'abc']],
    'status array' => [['status' => ['active']]],
    'customer_id array' => [['customer_id' => [1]]],
    'tanggal bukan format' => [['date_from' => '01-03-2026']],
    'tanggal mustahil' => [['date_to' => '2026-02-31']],
    'tanggal array' => [['date_from' => ['2026-03-01']]],
    'rentang terbalik' => [['date_from' => '2026-05-01', 'date_to' => '2026-04-01']],
]);

// --- Resource pengakuan & endpoint item layak tagih --------------------------
test('riwayat pengakuan memuat nomor jurnal untuk tautan jurnal', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $recognition = ProjectRevenueRecognition::factory()->create(['project_id' => $project->id, 'branch_id' => $this->branch->id]);

    Sanctum::actingAs(prUser($this->branch, ['project']), ['*']);

    $row = getJson("/api/projects/{$project->ulid}/revenue-recognitions")->assertOk()->json('data.0');

    expect($row)->toHaveKey('journal_entry')
        ->and($row['id'])->toBe($recognition->id);
});

test('item layak tagih T&M hanya jam billable timesheet approved yang belum ditagih', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id, 'billing_type' => 'time_and_material', 'customer_id' => Customer::factory()->create()->id]);
    $approved = ProjectTimesheet::factory()->create(['branch_id' => $this->branch->id, 'company_id' => $this->branch->company_id, 'status' => ProjectTimesheet::STATUS_APPROVED]);
    $draft = ProjectTimesheet::factory()->create(['branch_id' => $this->branch->id, 'company_id' => $this->branch->company_id, 'status' => ProjectTimesheet::STATUS_DRAFT, 'week_start_date' => '2026-01-05', 'week_end_date' => '2026-01-11']);

    $make = fn (ProjectTimesheet $sheet, array $attrs): ProjectTimesheetEntry => ProjectTimesheetEntry::query()->create([
        'project_timesheet_id' => $sheet->id,
        'project_id' => $project->id,
        'work_date' => $sheet->week_start_date->toDateString(),
        'hours' => '8.00',
        'is_billable' => true,
        'hourly_bill_rate' => '250000.00',
        'billable_amount' => '2000000.00',
        ...$attrs,
    ]);
    $ok = $make($approved, []);
    $make($approved, ['is_billable' => false, 'billable_amount' => '0.00']);
    $make($draft, []);

    Sanctum::actingAs(prUser($this->branch, ['project', 'project.bill']), ['*']);

    $data = getJson("/api/projects/{$project->ulid}/billable-items")->assertOk()->json('data');

    expect($data['mode'])->toBe('time_and_material')
        ->and($data['billable'])->toBeTrue()
        ->and($data['milestones'])->toBe([])
        ->and(collect($data['entries'])->pluck('id')->all())->toBe([$ok->id])
        ->and($data['entries'][0]['billable_amount'])->toBe('2000000.00');
});

test('item layak tagih milestone hanya yang achieved dan belum tertaut faktur', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id, 'billing_type' => 'milestone', 'customer_id' => Customer::factory()->create()->id]);
    $ready = ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '5000000.00']);
    ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 2, 'status' => 'pending', 'amount' => '3000000.00']);
    ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 3, 'status' => 'billed', 'amount' => '2000000.00']);

    Sanctum::actingAs(prUser($this->branch, ['project', 'project.bill']), ['*']);

    $data = getJson("/api/projects/{$project->ulid}/billable-items")->assertOk()->json('data');

    expect($data['mode'])->toBe('milestone')
        ->and($data['entries'])->toBe([])
        ->and(collect($data['milestones'])->pluck('id')->all())->toBe([$ready->id]);
});

test('item layak tagih: proyek tanpa pelanggan atau internal ditandai tidak dapat ditagih', function () {
    $internal = Project::factory()->create(['branch_id' => $this->branch->id, 'billing_type' => 'internal']);

    Sanctum::actingAs(prUser($this->branch, ['project', 'project.bill']), ['*']);

    getJson("/api/projects/{$internal->ulid}/billable-items")->assertOk()->assertJsonPath('data.billable', false);
});

test('item layak tagih wajib izin project.bill, cabang lain 404, dan ULID tidak dikenal 404', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id, 'billing_type' => 'milestone']);
    $foreign = Project::factory()->create(['branch_id' => Branch::factory()->create()->id, 'billing_type' => 'milestone']);

    Sanctum::actingAs(prUser($this->branch, ['project']), ['*']);
    getJson("/api/projects/{$project->ulid}/billable-items")->assertForbidden();

    Sanctum::actingAs(prUser($this->branch, ['project', 'project.bill']), ['*']);
    getJson("/api/projects/{$foreign->ulid}/billable-items")->assertNotFound();
    getJson('/api/projects/01JZZZZZZZZZZZZZZZZZZZZZZZ/billable-items')->assertNotFound();
});
