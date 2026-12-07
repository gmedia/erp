<?php

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\ExpenseClaims\PostExpenseClaimAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\Projects\PostProjectLaborAbsorptionAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use App\Models\ExpenseClaimLine;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\Setting;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('projects');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

const PC_MIGRATION = '2026_12_30_000064_add_project_cost_tagging_columns';

const PC_WEEK_END = '2026-03-08';

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    Setting::set('treasury_expense_payable_account_id', (string) pcAccount('21250')->id);

    $this->coa = $coa;
    $this->branch = Branch::factory()->create();
    $this->project = Project::factory()->create(['branch_id' => $this->branch->id]);
});

function pcAccount(string $code): Account
{
    return Account::query()
        ->where('coa_version_id', CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id'))
        ->where('code', $code)
        ->firstOrFail();
}

/**
 * @param  list<string>  $permissions
 */
function pcUser(Branch $branch, array $permissions): User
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

/**
 * Jurnal posted dua baris (debit akun A, kredit akun B) dengan tag proyek opsional pada baris tertentu.
 *
 * @param  array<string, mixed>  $debitTag
 * @param  array<string, mixed>  $creditTag
 */
function pcPostedJournal(Branch $branch, string $debitCode, string $creditCode, string $amount, array $debitTag = [], array $creditTag = []): JournalEntry
{
    return app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Jurnal uji biaya proyek',
        'status' => 'posted',
        'branch_id' => $branch->id,
        'lines' => [
            [...$debitTag, 'account_id' => pcAccount($debitCode)->id, 'debit' => $amount, 'credit' => '0.00'],
            [...$creditTag, 'account_id' => pcAccount($creditCode)->id, 'debit' => '0.00', 'credit' => $amount],
        ],
    ]);
}

/**
 * @param  list<array{project: Project, task: ProjectTask|null, cost: string}>  $entries
 */
function pcApprovedTimesheet(Branch $branch, array $entries, string $status = ProjectTimesheet::STATUS_APPROVED): ProjectTimesheet
{
    $sheet = ProjectTimesheet::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => $status,
        'week_start_date' => '2026-03-02',
        'week_end_date' => PC_WEEK_END,
    ]);

    foreach ($entries as $entry) {
        ProjectTimesheetEntry::query()->create([
            'project_timesheet_id' => $sheet->id,
            'project_id' => $entry['project']->id,
            'project_task_id' => $entry['task']?->id,
            'work_date' => '2026-03-03',
            'hours' => '8.00',
            'hourly_cost_rate' => '100000.00',
            'cost_amount' => $entry['cost'],
        ]);
    }

    return $sheet;
}

/**
 * Selisih debit-kredit seluruh baris akun beban pada jurnal tertentu (BCMath).
 */
function pcNetExpense(JournalEntry $journal): string
{
    $types = Account::query()->whereIn('id', $journal->lines->pluck('account_id'))->pluck('type', 'id');
    $net = '0.00';

    foreach ($journal->lines as $line) {
        if ($types[$line->account_id] === 'expense') {
            $net = bcadd($net, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
        }
    }

    return $net;
}

// --- Migrasi 000064 --------------------------------------------------------
test('migrasi 000064 down() aman InnoDB lalu up() ulang idempoten', function () {
    $migration = require database_path('migrations/' . PC_MIGRATION . '.php');
    $tagged = ['expense_claim_lines', 'supplier_bill_items', 'journal_entry_lines'];

    // DDL memicu implicit commit di MariaDB: skema wajib dipulihkan dan state migrasi di-reset.
    try {
        $migration->down();

        foreach ($tagged as $table) {
            expect(Schema::hasColumn($table, 'project_id'))->toBeFalse()
                ->and(Schema::hasColumn($table, 'project_task_id'))->toBeFalse();
        }
        expect(Schema::hasColumn('project_timesheets', 'labor_absorption_journal_entry_id'))->toBeFalse();

        // down() dua kali tidak error (sudah bersih).
        $migration->down();

        $migration->up();
        $migration->up();

        foreach ($tagged as $table) {
            expect(Schema::hasColumn($table, 'project_id'))->toBeTrue()
                ->and(Schema::hasColumn($table, 'project_task_id'))->toBeTrue();
        }
        expect(Schema::hasColumn('project_timesheets', 'labor_absorption_journal_entry_id'))->toBeTrue()
            ->and(Schema::hasColumn('project_timesheets', 'labor_absorbed_at'))->toBeTrue();
    } finally {
        if (! Schema::hasColumn('journal_entry_lines', 'project_id')) {
            $migration->up();
        }
        RefreshDatabaseState::$migrated = false;
    }
});

test('menghapus proyek menjadikan tag baris jurnal null (nullOnDelete) tanpa menghapus baris', function () {
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $journal = pcPostedJournal($this->branch, '52000', '11110', '500000.00', ['project_id' => $this->project->id, 'project_task_id' => $task->id]);

    $this->project->delete();

    $line = $journal->lines()->orderBy('id')->first();

    expect($line->project_id)->toBeNull()->and($line->project_task_id)->toBeNull();
});

// --- Forwarding & validasi jurnal -----------------------------------------
test('jurnal tanpa tag proyek tetap membawa project_id null (kompatibel mundur)', function () {
    $journal = pcPostedJournal($this->branch, '52000', '11110', '100000.00');

    expect(JournalEntryLine::query()->where('journal_entry_id', $journal->id)->whereNotNull('project_id')->count())->toBe(0);
});

test('jurnal manual via API meneruskan project_id dan project_task_id dan memperbaruinya', function () {
    Sanctum::actingAs(pcUser($this->branch, ['journal_entry', 'journal_entry.create', 'journal_entry.edit']), ['*']);
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $payload = [
        'entry_date' => '2026-03-10',
        'description' => 'Biaya instalasi proyek',
        'branch_id' => $this->branch->id,
        'lines' => [
            ['account_id' => pcAccount('52000')->id, 'debit' => '250000', 'credit' => '0', 'project_id' => $this->project->id, 'project_task_id' => $task->id],
            ['account_id' => pcAccount('11110')->id, 'debit' => '0', 'credit' => '250000'],
        ],
    ];

    $created = postJson('/api/journal-entries', $payload)->assertCreated()
        ->assertJsonPath('data.lines.0.project_id', $this->project->id)
        ->assertJsonPath('data.lines.0.project_task_id', $task->id)
        ->assertJsonPath('data.lines.1.project_id', null);

    $journal = JournalEntry::query()->findOrFail($created->json('data.id'));
    $payload['lines'][0]['project_task_id'] = null;

    putJson('/api/journal-entries/' . $journal->id, $payload)->assertOk()
        ->assertJsonPath('data.lines.0.project_id', $this->project->id)
        ->assertJsonPath('data.lines.0.project_task_id', null);
});

test('tugas milik proyek lain ditolak 422 dan tugas tanpa proyek ditolak 422', function () {
    Sanctum::actingAs(pcUser($this->branch, ['journal_entry', 'journal_entry.create']), ['*']);
    $foreignTask = ProjectTask::factory()->create(['project_id' => Project::factory()->create(['branch_id' => $this->branch->id])->id]);
    $before = JournalEntry::query()->count();
    $base = [
        'entry_date' => '2026-03-10',
        'description' => 'Uji lintas proyek',
        'branch_id' => $this->branch->id,
    ];
    $credit = ['account_id' => pcAccount('11110')->id, 'debit' => '0', 'credit' => '1000'];

    postJson('/api/journal-entries', [...$base, 'lines' => [
        ['account_id' => pcAccount('52000')->id, 'debit' => '1000', 'credit' => '0', 'project_id' => $this->project->id, 'project_task_id' => $foreignTask->id],
        $credit,
    ]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.project_task_id']);

    postJson('/api/journal-entries', [...$base, 'lines' => [
        ['account_id' => pcAccount('52000')->id, 'debit' => '1000', 'credit' => '0', 'project_task_id' => $foreignTask->id],
        $credit,
    ]])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.project_id']);

    expect(JournalEntry::query()->count())->toBe($before);
});

test('proyek perusahaan lain ditolak 422 dan input array tidak pernah 500', function () {
    Sanctum::actingAs(pcUser($this->branch, ['journal_entry', 'journal_entry.create']), ['*']);
    $otherCompany = Company::factory()->create();
    $foreign = Project::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        'company_id' => $otherCompany->id,
    ]);
    $before = JournalEntry::query()->count();
    $line = fn (mixed $projectId): array => [
        'entry_date' => '2026-03-10',
        'description' => 'Uji lintas perusahaan',
        'branch_id' => $this->branch->id,
        'lines' => [
            ['account_id' => pcAccount('52000')->id, 'debit' => '1000', 'credit' => '0', 'project_id' => $projectId],
            ['account_id' => pcAccount('11110')->id, 'debit' => '0', 'credit' => '1000'],
        ],
    ];

    postJson('/api/journal-entries', $line($foreign->id))->assertUnprocessable()->assertJsonValidationErrors(['lines.0.project_id']);
    postJson('/api/journal-entries', $line([1, 2]))->assertUnprocessable();
    postJson('/api/journal-entries', $line([['x' => 1]]))->assertUnprocessable();
    expect(JournalEntry::query()->count())->toBe($before);
});

test('action jurnal menolak tag lintas perusahaan walau dipanggil langsung', function () {
    $otherCompany = Company::factory()->create();
    $foreign = Project::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        'company_id' => $otherCompany->id,
    ]);

    expect(fn () => pcPostedJournal($this->branch, '52000', '11110', '1000.00', ['project_id' => $foreign->id]))
        ->toThrow(ValidationException::class);
});

// --- Penyerapan tenaga kerja ----------------------------------------------
test('serapan tenaga kerja menjurnal Dr 51300 / Cr 52100 seimbang, bertag, dan beban bersih tidak berubah', function () {
    $taskA = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $taskB = ProjectTask::factory()->create(['project_id' => $this->project->id]);
    $sheet = pcApprovedTimesheet($this->branch, [
        ['project' => $this->project, 'task' => $taskA, 'cost' => '800000.00'],
        ['project' => $this->project, 'task' => $taskA, 'cost' => '200000.10'],
        ['project' => $this->project, 'task' => $taskB, 'cost' => '300000.05'],
    ]);

    $absorbed = app(PostProjectLaborAbsorptionAction::class)->execute($sheet);
    $journal = JournalEntry::query()->with('lines')->findOrFail($absorbed->labor_absorption_journal_entry_id);

    expect($journal->status)->toBe('posted')
        ->and($journal->source_type)->toBe(ProjectTimesheet::class)
        ->and((int) $journal->source_id)->toBe($sheet->id)
        ->and(bccomp((string) $journal->lines->sum('debit'), (string) $journal->lines->sum('credit'), 2))->toBe(0)
        ->and(pcNetExpense($journal))->toBe('0.00');

    $direct = $journal->lines->where('account_id', pcAccount('51300')->id);
    $wages = $journal->lines->where('account_id', pcAccount('52100')->id);

    expect($direct)->toHaveCount(2)
        ->and((string) $direct->firstWhere('project_task_id', $taskA->id)->debit)->toBe('1000000.10')
        ->and((string) $direct->firstWhere('project_task_id', $taskB->id)->debit)->toBe('300000.05')
        ->and($direct->every(fn ($line): bool => (int) $line->project_id === $this->project->id))->toBeTrue()
        ->and($wages->every(fn ($line): bool => $line->project_id === null))->toBeTrue()
        ->and((string) $wages->sum('credit'))->toBe('1300000.15')
        ->and($absorbed->labor_absorbed_at)->not->toBeNull();
});

test('serapan tenaga kerja idempoten: panggilan kedua 422 dan hanya satu jurnal', function () {
    Sanctum::actingAs(pcUser($this->branch, ['project_timesheet', 'project_timesheet.edit']), ['*']);
    $sheet = pcApprovedTimesheet($this->branch, [['project' => $this->project, 'task' => null, 'cost' => '400000.00']]);

    postJson("/api/project-timesheets/{$sheet->ulid}/absorb-labor")->assertOk()
        ->assertJsonPath('data.ulid', $sheet->ulid);
    postJson("/api/project-timesheets/{$sheet->ulid}/absorb-labor")->assertUnprocessable();

    expect(JournalEntry::query()->where('source_type', ProjectTimesheet::class)->where('source_id', $sheet->id)->count())->toBe(1)
        ->and($sheet->fresh()->labor_absorption_journal_entry_id)->not->toBeNull();
});

test('serapan hanya untuk timesheet approved dan tanpa biaya ditolak 422', function () {
    $draft = pcApprovedTimesheet($this->branch, [['project' => $this->project, 'task' => null, 'cost' => '100000.00']], ProjectTimesheet::STATUS_SUBMITTED);
    $empty = pcApprovedTimesheet($this->branch, [['project' => $this->project, 'task' => null, 'cost' => '0.00']]);

    expect(fn () => app(PostProjectLaborAbsorptionAction::class)->execute($draft))->toThrow(Exception::class);
    expect(fn () => app(PostProjectLaborAbsorptionAction::class)->execute($empty))->toThrow(Exception::class);
    expect(JournalEntry::query()->where('source_type', ProjectTimesheet::class)->count())->toBe(0);
});

test('serapan di periode tertutup ditolak 422 tanpa jurnal dan tanpa penanda', function () {
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
    ]);
    $sheet = pcApprovedTimesheet($this->branch, [['project' => $this->project, 'task' => null, 'cost' => '400000.00']]);

    expect(fn () => app(PostProjectLaborAbsorptionAction::class)->execute($sheet))->toThrow(ValidationException::class);

    expect(JournalEntry::query()->where('source_type', ProjectTimesheet::class)->count())->toBe(0)
        ->and($sheet->fresh()->labor_absorption_journal_entry_id)->toBeNull();
});

test('endpoint serapan: lintas cabang 404 sebelum validasi dan tanpa izin edit 403', function () {
    $otherBranch = Branch::factory()->create();
    $foreign = pcApprovedTimesheet($otherBranch, [['project' => Project::factory()->create(['branch_id' => $otherBranch->id]), 'task' => null, 'cost' => '100000.00']]);
    $own = pcApprovedTimesheet($this->branch, [['project' => $this->project, 'task' => null, 'cost' => '100000.00']]);

    Sanctum::actingAs(pcUser($this->branch, ['project_timesheet', 'project_timesheet.approve']), ['*']);
    postJson("/api/project-timesheets/{$own->ulid}/absorb-labor")->assertForbidden();

    Sanctum::actingAs(pcUser($this->branch, ['project_timesheet', 'project_timesheet.edit']), ['*']);
    postJson("/api/project-timesheets/{$foreign->ulid}/absorb-labor")->assertNotFound();
});

// --- Roll-up biaya klaim & tagihan pemasok ---------------------------------
test('klaim beban dan tagihan pemasok bertag meneruskan tag ke jurnal posting', function () {
    $task = ProjectTask::factory()->create(['project_id' => $this->project->id]);

    $claim = pcPostedClaim($this->branch, ['project_id' => $this->project->id, 'project_task_id' => $task->id], '1000000.00');
    $bill = pcPostedBill($this->branch, ['project_id' => $this->project->id, 'project_task_id' => $task->id], '2000000.00');

    $claimLines = JournalEntryLine::query()->where('journal_entry_id', $claim->journal_entry_id)->whereNotNull('project_id')->get();
    $billLines = JournalEntryLine::query()->where('journal_entry_id', $bill->journal_entry_id)->whereNotNull('project_id')->get();

    expect($claimLines)->toHaveCount(1)
        ->and((string) $claimLines->first()->debit)->toBe('1000000.00')
        ->and((int) $claimLines->first()->project_task_id)->toBe($task->id)
        ->and($billLines)->toHaveCount(1)
        ->and((string) $billLines->first()->debit)->toBe('2000000.00')
        ->and((int) $billLines->first()->project_id)->toBe($this->project->id);
});

test('klaim beban tanpa tag memposting jurnal identik tanpa project_id', function () {
    $claim = pcPostedClaim($this->branch, [], '750000.00');

    expect(JournalEntryLine::query()->where('journal_entry_id', $claim->journal_entry_id)->whereNotNull('project_id')->count())->toBe(0);
});

/**
 * @param  array<string, mixed>  $tag
 */
function pcPostedClaim(Branch $branch, array $tag, string $amount): ExpenseClaim
{
    $employee = pcUser($branch, [])->employee;
    $category = ExpenseCategory::factory()->create([
        'default_account_id' => pcAccount('52000')->id,
        'requires_receipt' => false,
        'max_amount_per_claim' => null,
    ]);
    $claim = ExpenseClaim::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'claim_date' => '2026-03-10',
        'total_amount' => $amount,
        'base_total_amount' => $amount,
        'status' => ExpenseClaim::STATUS_APPROVED,
    ]);
    ExpenseClaimLine::factory()->create([
        ...$tag,
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'expense_date' => '2026-03-10',
        'amount' => $amount,
        'base_amount' => $amount,
    ]);

    return app(PostExpenseClaimAction::class)->execute($claim);
}

/**
 * @param  array<string, mixed>  $tag
 */
function pcPostedBill(Branch $branch, array $tag, string $amount): SupplierBill
{
    $bill = SupplierBill::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-10',
        'status' => 'confirmed',
        'subtotal' => $amount,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $amount,
        'amount_due' => $amount,
    ]);
    SupplierBillItem::factory()->create([
        ...$tag,
        'supplier_bill_id' => $bill->id,
        'product_id' => null,
        'account_id' => pcAccount('52000')->id,
        'quantity' => '1.00',
        'unit_price' => $amount,
        'discount_percent' => '0',
        'tax_percent' => '0',
        'line_total' => $amount,
    ]);

    app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    return $bill->fresh();
}

// --- Profitabilitas --------------------------------------------------------
test('profitabilitas proyek: matematika BCMath, tanpa hitung ganda subledger dan GL, rincian per tugas', function () {
    $project = Project::factory()->create([
        'branch_id' => $this->branch->id,
        'contract_value' => '20000000.00',
        'budget_amount' => '10000000.00',
    ]);
    $taskA = ProjectTask::factory()->create(['project_id' => $project->id, 'budget_amount' => '4000000.00', 'sort_order' => 1]);
    $taskB = ProjectTask::factory()->create(['project_id' => $project->id, 'budget_amount' => '1000000.00', 'sort_order' => 2]);

    // Tenaga kerja 800.000 (tugas A), klaim 1.000.000 (tugas A), tagihan 2.000.000 (tugas B).
    app(PostProjectLaborAbsorptionAction::class)->execute(
        pcApprovedTimesheet($this->branch, [['project' => $project, 'task' => $taskA, 'cost' => '800000.00']]),
    );
    pcPostedClaim($this->branch, ['project_id' => $project->id, 'project_task_id' => $taskA->id], '1000000.00');
    pcPostedBill($this->branch, ['project_id' => $project->id, 'project_task_id' => $taskB->id], '2000000.00');
    // Pendapatan diakui 5.000.000 lewat jurnal bertag.
    pcPostedJournal($this->branch, '11110', '41300', '5000000.00', [], ['project_id' => $project->id]);
    // Jurnal draft dan biaya proyek lain tidak boleh ikut.
    app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Draft',
        'status' => 'draft',
        'branch_id' => $this->branch->id,
        'lines' => [
            ['account_id' => pcAccount('52000')->id, 'debit' => '999.00', 'credit' => '0.00', 'project_id' => $project->id],
            ['account_id' => pcAccount('11110')->id, 'debit' => '0.00', 'credit' => '999.00'],
        ],
    ]);
    pcPostedJournal($this->branch, '52000', '11110', '777.00', ['project_id' => $this->project->id]);

    Sanctum::actingAs(pcUser($this->branch, ['project_profitability_report']), ['*']);

    $data = getJson("/api/projects/{$project->ulid}/profitability")->assertOk()->json('data');

    expect($data['contract_value'])->toBe('20000000.00')
        ->and($data['budget_amount'])->toBe('10000000.00')
        ->and($data['actual_labor_cost'])->toBe('800000.00')
        ->and($data['actual_expense_cost'])->toBe('3000000.00')
        ->and($data['total_actual_cost'])->toBe('3800000.00')
        ->and($data['recognized_revenue'])->toBe('5000000.00')
        ->and($data['gross_margin'])->toBe('1200000.00')
        ->and($data['gross_margin_percent'])->toBe('24.00')
        ->and($data['budget_variance'])->toBe('6200000.00')
        ->and($data['budget_utilization_percent'])->toBe('38.00')
        ->and($data['pending_expense_cost'])->toBe('0.00');

    $tasks = collect($data['tasks'])->keyBy('project_task_id');

    expect($tasks[$taskA->id]['actual_labor_cost'])->toBe('800000.00')
        ->and($tasks[$taskA->id]['actual_expense_cost'])->toBe('1000000.00')
        ->and($tasks[$taskA->id]['total_actual_cost'])->toBe('1800000.00')
        ->and($tasks[$taskA->id]['budget_variance'])->toBe('2200000.00')
        ->and($tasks[$taskA->id]['budget_utilization_percent'])->toBe('45.00')
        ->and($tasks[$taskB->id]['total_actual_cost'])->toBe('2000000.00')
        ->and($tasks[$taskB->id]['budget_utilization_percent'])->toBe('200.00');

    // Laporan daftar memuat metrik yang sama dan filter tanggal mengecualikan jurnal di luar rentang.
    $list = getJson('/api/reports/project-profitability?search=' . urlencode($project->project_number))->assertOk();
    expect($list->json('data.0.total_actual_cost'))->toBe('3800000.00');

    $outside = getJson('/api/reports/project-profitability?date_from=2027-01-01&date_to=2027-01-31&search=' . urlencode($project->project_number))->assertOk();
    expect($outside->json('data.0.total_actual_cost'))->toBe('0.00')
        ->and($outside->json('data.0.gross_margin_percent'))->toBeNull();
});

test('komitmen belum diposting dilaporkan terpisah dan tidak masuk total biaya aktual', function () {
    $category = ExpenseCategory::factory()->create(['default_account_id' => pcAccount('52000')->id]);
    $claim = ExpenseClaim::factory()->create([
        'employee_id' => pcUser($this->branch, [])->employee->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'status' => ExpenseClaim::STATUS_APPROVED,
        'total_amount' => '600000.00',
        'base_total_amount' => '600000.00',
    ]);
    ExpenseClaimLine::factory()->create([
        'expense_claim_id' => $claim->id,
        'expense_category_id' => $category->id,
        'project_id' => $this->project->id,
        'amount' => '600000.00',
        'base_amount' => '600000.00',
    ]);

    Sanctum::actingAs(pcUser($this->branch, ['project_profitability_report']), ['*']);

    getJson("/api/projects/{$this->project->ulid}/profitability")->assertOk()
        ->assertJsonPath('data.pending_expense_cost', '600000.00')
        ->assertJsonPath('data.total_actual_cost', '0.00');
});

test('profitabilitas lintas cabang 404 sebelum validasi filter dan tidak bocor di daftar', function () {
    $otherBranch = Branch::factory()->create();
    $foreign = Project::factory()->create(['branch_id' => $otherBranch->id]);

    Sanctum::actingAs(pcUser($this->branch, ['project_profitability_report']), ['*']);

    getJson("/api/projects/{$foreign->ulid}/profitability?date_from=bukan-tanggal")->assertNotFound();
    getJson("/api/projects/{$this->project->ulid}/profitability?date_from=bukan-tanggal")->assertUnprocessable();
    getJson("/api/projects/{$this->project->ulid}/profitability?date_from=2026-02-31")->assertUnprocessable();
    getJson("/api/projects/{$this->project->ulid}/profitability?date_from=2026-05-01&date_to=2026-04-01")->assertUnprocessable();
    getJson("/api/projects/{$this->project->ulid}/profitability?date_from[]=2026-05-01")->assertUnprocessable();

    $ids = collect(getJson('/api/reports/project-profitability')->assertOk()->json('data'))->pluck('project_id');
    expect($ids->all())->toBe([$this->project->id]);
});

test('profitabilitas tanpa izin laporan ditolak 403', function () {
    Sanctum::actingAs(pcUser($this->branch, ['project']), ['*']);

    getJson("/api/projects/{$this->project->ulid}/profitability")->assertForbidden();
    getJson('/api/reports/project-profitability')->assertForbidden();
});

test('tidak ada baris jurnal bertag yang tersisa antar test (isolasi data)', function () {
    expect(DB::table('journal_entry_lines')->whereNotNull('project_id')->count())->toBe(0);
});
