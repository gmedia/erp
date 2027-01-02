<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetRevision;
use App\Models\BudgetThresholdAlert;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use App\Services\Budget\BudgetCommitmentChecker;
use App\Services\BudgetVarianceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('budgets');

/**
 * @return list<string>
 */
function braPermissions(): array
{
    return [
        'budget',
        'budget.create',
        'budget.edit',
        'budget.delete',
        'budget.revise',
        'budget.approve_revision',
        'budget.view_alerts',
        'budget.acknowledge_alert',
    ];
}

/**
 * @param  list<array{account_id: int, allocated_amount: string}>  $lines
 * @return array{budget: Budget, lines: list<BudgetLine>}
 */
function braBudget(Company $company, FiscalYear $fiscalYear, string $status = 'approved', ?array $lines = null): array
{
    $lines ??= [];
    $total = '0.00';

    foreach ($lines as $line) {
        $total = bcadd($total, $line['allocated_amount'], 2);
    }

    $budget = Budget::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => $status,
        'total_amount' => $total,
        'approved_by' => $status === 'draft' ? null : User::factory()->create()->id,
        'approved_at' => $status === 'draft' ? null : now(),
    ]);

    $budgetLines = [];

    foreach ($lines as $line) {
        $budgetLines[] = BudgetLine::factory()->create([
            'budget_id' => $budget->id,
            'account_id' => $line['account_id'],
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'allocated_amount' => $line['allocated_amount'],
        ]);
    }

    return ['budget' => $budget, 'lines' => $budgetLines];
}

function braPostExpense(Company $company, FiscalYear $fiscalYear, Account $account, string $amount): void
{
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => '2026-01-15',
        'status' => 'posted',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $account->id,
        'debit' => $amount,
        'credit' => '0.00',
    ]);
}

function braAlert(Budget $budget, ?BudgetLine $line, int $threshold, string $suffix, ?int $branchId = null): BudgetThresholdAlert
{
    return BudgetThresholdAlert::query()->create([
        'company_id' => $budget->company_id,
        'branch_id' => $branchId,
        'budget_id' => $budget->id,
        'budget_line_id' => $line?->id,
        'threshold_percent' => $threshold,
        'period_key' => $line !== null ? '2026-01' : '2026',
        'idempotency_key' => sprintf(
            '%d:%d:%s:%d:%s:%s',
            $budget->company_id,
            $budget->id,
            $line !== null ? (string) $line->id : 'total',
            $threshold,
            $line !== null ? '2026-01' : '2026',
            $suffix,
        ),
        'budget_amount' => '1000.00',
        'actual_amount' => '800.00',
        'committed_amount' => '0.00',
        'utilization_percent' => '80.00',
        'status' => BudgetThresholdAlert::STATUS_OPEN,
        'triggered_at' => now(),
    ]);
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $this->expenseAccount = Account::factory()->create(['type' => 'expense', 'code' => '51901']);
    $this->otherExpenseAccount = Account::factory()->create(['type' => 'expense', 'code' => '51902']);
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->user = createCompanyUser($this->companyA, braPermissions());
    Sanctum::actingAs($this->user, ['*']);
});

test('creating a revision derives previous amounts server-side and leaves budget untouched', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
        ['account_id' => $this->otherExpenseAccount->id, 'allocated_amount' => '500.00'],
    ]);
    $budget = $fixture['budget'];
    [$lineOne, $lineTwo] = $fixture['lines'];

    $response = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Penyesuaian rencana belanja',
        'lines' => [
            ['budget_line_id' => $lineOne->id, 'new_amount' => '1500.00', 'previous_amount' => '999999.00'],
            ['budget_line_id' => $lineTwo->id, 'new_amount' => '400.00'],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.revision_number', 1)
        ->assertJsonPath('data.previous_total_amount', '1500.00')
        ->assertJsonPath('data.new_total_amount', '1900.00')
        ->assertJsonPath('data.delta_amount', '400.00')
        ->assertJsonPath('data.lines.0.previous_amount', '1000.00')
        ->assertJsonPath('data.lines.0.new_amount', '1500.00')
        ->assertJsonPath('data.lines.0.delta_amount', '500.00')
        ->assertJsonPath('data.lines.1.previous_amount', '500.00')
        ->assertJsonPath('data.lines.1.delta_amount', '-100.00');

    assertDatabaseHas('budget_revisions', [
        'budget_id' => $budget->id,
        'revision_number' => 1,
        'status' => 'draft',
        'previous_total_amount' => '1500.00',
        'new_total_amount' => '1900.00',
        'requested_by' => $this->user->id,
    ]);
    assertDatabaseHas('budget_revision_lines', [
        'budget_line_id' => $lineOne->id,
        'account_id' => $this->expenseAccount->id,
        'previous_amount' => '1000.00',
        'new_amount' => '1500.00',
        'delta_amount' => '500.00',
    ]);
    assertDatabaseHas('budget_lines', ['id' => $lineOne->id, 'allocated_amount' => '1000.00']);
    assertDatabaseHas('budgets', ['id' => $budget->id, 'total_amount' => '1500.00', 'revision_number' => 0]);
});

test('approving a revision atomically updates budget lines, total, and revision_number', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
        ['account_id' => $this->otherExpenseAccount->id, 'allocated_amount' => '500.00'],
    ]);
    $budget = $fixture['budget'];
    [$lineOne, $lineTwo] = $fixture['lines'];

    $revisionUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Revisi anggaran triwulan',
        'lines' => [
            ['budget_line_id' => $lineOne->id, 'new_amount' => '1500.00'],
            ['budget_line_id' => $lineTwo->id, 'new_amount' => '400.00'],
        ],
    ])->assertCreated()->json('data.ulid');

    $response = postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/approve", [
        'review_notes' => 'Disetujui direksi',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.reviewed_by.id', $this->user->id)
        ->assertJsonPath('data.review_notes', 'Disetujui direksi');

    $revision = BudgetRevision::query()->where('ulid', $revisionUlid)->sole();
    expect($revision->reviewed_at)->not->toBeNull();

    assertDatabaseHas('budget_lines', ['id' => $lineOne->id, 'allocated_amount' => '1500.00']);
    assertDatabaseHas('budget_lines', ['id' => $lineTwo->id, 'allocated_amount' => '400.00']);
    assertDatabaseHas('budgets', [
        'id' => $budget->id,
        'total_amount' => '1900.00',
        'revision_number' => 1,
    ]);

    $variance = app(BudgetVarianceService::class)->calculateVariance($budget->refresh()->load('lines.account'));
    expect($variance->sum('allocated'))->toBe(1900.0);

    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_not_draft');
});

test('approving a stale revision is rejected and does not overwrite a newer approved revision', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    $revisionOneUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Revisi pertama',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertCreated()->json('data.ulid');

    $revisionTwoUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Revisi kedua',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1500.00']],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionTwoUlid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    assertDatabaseHas('budget_lines', ['id' => $line->id, 'allocated_amount' => '1500.00']);
    assertDatabaseHas('budgets', [
        'id' => $budget->id,
        'total_amount' => '1500.00',
        'revision_number' => 2,
    ]);

    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionOneUlid}/approve")
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'budget.revision_stale');

    assertDatabaseHas('budget_lines', ['id' => $line->id, 'allocated_amount' => '1500.00']);
    assertDatabaseHas('budgets', [
        'id' => $budget->id,
        'total_amount' => '1500.00',
        'revision_number' => 2,
    ]);
    assertDatabaseHas('budget_revisions', [
        'ulid' => $revisionOneUlid,
        'status' => 'draft',
    ]);
});

test('rejecting a revision leaves budget lines and totals untouched', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'locked', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    $revisionUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Usulan tambahan',
        'lines' => [
            ['budget_line_id' => $line->id, 'new_amount' => '1800.00'],
        ],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/reject", [
        'review_notes' => 'Belum ada dukungan anggaran',
    ])->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.reviewed_by.id', $this->user->id)
        ->assertJsonPath('data.review_notes', 'Belum ada dukungan anggaran');

    assertDatabaseHas('budget_lines', ['id' => $line->id, 'allocated_amount' => '1000.00']);
    assertDatabaseHas('budgets', ['id' => $budget->id, 'total_amount' => '1000.00', 'revision_number' => 0]);
    assertDatabaseHas('budget_revisions', ['ulid' => $revisionUlid, 'status' => 'rejected']);

    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_not_draft');
});

test('only draft revisions can be deleted', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    $draftUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Draf yang akan dihapus',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1200.00']],
    ])->assertCreated()->json('data.ulid');

    $revision = BudgetRevision::query()->where('ulid', $draftUlid)->sole();

    deleteJson("/api/budgets/{$budget->ulid}/revisions/{$draftUlid}")->assertNoContent();
    assertDatabaseMissing('budget_revisions', ['id' => $revision->id]);
    assertDatabaseMissing('budget_revision_lines', ['budget_revision_id' => $revision->id]);

    $approvedUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Draf yang disetujui',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/budgets/{$budget->ulid}/revisions/{$approvedUlid}/approve")->assertOk();

    deleteJson("/api/budgets/{$budget->ulid}/revisions/{$approvedUlid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_not_draft');
    assertDatabaseHas('budget_revisions', ['ulid' => $approvedUlid, 'status' => 'approved']);
});

test('revisions require an approved or locked budget and valid line membership', function () {
    $draft = braBudget($this->companyA, $this->fiscalYear, 'draft', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $draftLine = $draft['lines'][0];

    postJson("/api/budgets/{$draft['budget']->ulid}/revisions", [
        'reason' => 'Tidak boleh',
        'lines' => [['budget_line_id' => $draftLine->id, 'new_amount' => '1200.00']],
    ])->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_requires_active_budget');

    $approved = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $other = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->otherExpenseAccount->id, 'allocated_amount' => '500.00'],
    ]);
    $approvedLine = $approved['lines'][0];
    $foreignLine = $other['lines'][0];

    postJson("/api/budgets/{$approved['budget']->ulid}/revisions", [
        'reason' => 'Baris anggaran lain',
        'lines' => [['budget_line_id' => $foreignLine->id, 'new_amount' => '600.00']],
    ])->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_line_invalid');

    postJson("/api/budgets/{$approved['budget']->ulid}/revisions", [
        'reason' => 'Baris duplikat',
        'lines' => [
            ['budget_line_id' => $approvedLine->id, 'new_amount' => '1100.00'],
            ['budget_line_id' => $approvedLine->id, 'new_amount' => '1200.00'],
        ],
    ])->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.revision_line_invalid');
});

test('revision permissions are separated between requester and approver', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['budget']), ['*']);
    getJson("/api/budgets/{$budget->ulid}/revisions")->assertOk();
    postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Tanpa izin revisi',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertForbidden();

    $requester = createCompanyUser($this->companyA, ['budget', 'budget.revise']);
    Sanctum::actingAs($requester, ['*']);
    $revisionUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Dengan izin revisi',
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertCreated()->json('data.ulid');
    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/approve")->assertForbidden();

    $approver = createCompanyUser($this->companyA, ['budget', 'budget.approve_revision']);
    Sanctum::actingAs($approver, ['*']);
    postJson("/api/budgets/{$budget->ulid}/revisions/{$revisionUlid}/approve")
        ->assertOk()
        ->assertJsonPath('data.reviewed_by.id', $approver->id);
});

test('revision endpoints reject other company and other branch records', function () {
    $companyBBranch = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $foreignFixture = braBudget($this->companyB, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $foreignBudget = $foreignFixture['budget'];
    $foreignLine = $foreignFixture['lines'][0];

    getJson("/api/budgets/{$foreignBudget->ulid}/revisions")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/budgets/{$foreignBudget->ulid}/revisions", [
        'reason' => 'Lintas perusahaan',
        'lines' => [['budget_line_id' => $foreignLine->id, 'new_amount' => '1100.00']],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Baris anggaran perusahaan lain',
        'lines' => [['budget_line_id' => $foreignLine->id, 'new_amount' => '1100.00']],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Cabang perusahaan lain',
        'branch_id' => $companyBBranch->id,
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $branchARevisionUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Revisi cabang A',
        'branch_id' => $this->branchA->id,
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1100.00']],
    ])->assertCreated()->json('data.ulid');

    $branchBRevisionUlid = postJson("/api/budgets/{$budget->ulid}/revisions", [
        'reason' => 'Revisi cabang B',
        'branch_id' => $this->branchB->id,
        'lines' => [['budget_line_id' => $line->id, 'new_amount' => '1200.00']],
    ])->assertCreated()->json('data.ulid');

    $branchAUser = CreatesBranchScopedUser::make($this->branchA->id, braPermissions());
    Sanctum::actingAs($branchAUser, ['*']);

    $listed = getJson('/api/budget-revisions')->assertOk()->json('data.*.ulid');
    expect($listed)->toContain($branchARevisionUlid)
        ->and($listed)->not->toContain($branchBRevisionUlid);

    getJson("/api/budgets/{$budget->ulid}/revisions/{$branchBRevisionUlid}")->assertNotFound();
    postJson("/api/budgets/{$budget->ulid}/revisions/{$branchBRevisionUlid}/approve")->assertNotFound();
    deleteJson("/api/budgets/{$budget->ulid}/revisions/{$branchBRevisionUlid}")->assertNotFound();
    getJson("/api/budgets/{$budget->ulid}/revisions/{$branchARevisionUlid}")->assertOk();
});

test('threshold alerts trigger at 80, 90, and 100 percent and re-runs are idempotent', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    braPostExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '800.00');

    $this->artisan('budgets:check-thresholds', ['--company' => $this->companyA->id])
        ->assertSuccessful();

    $line80 = BudgetThresholdAlert::query()
        ->where('budget_id', $budget->id)
        ->where('budget_line_id', $line->id)
        ->where('threshold_percent', 80)
        ->sole();
    $total80 = BudgetThresholdAlert::query()
        ->where('budget_id', $budget->id)
        ->whereNull('budget_line_id')
        ->where('threshold_percent', 80)
        ->sole();

    expect($line80->utilization_percent)->toBe('80.00')
        ->and($line80->period_key)->toBe('2026-01')
        ->and($line80->status)->toBe('open')
        ->and($total80->utilization_percent)->toBe('80.00')
        ->and($total80->period_key)->toBe('2026')
        ->and(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(2);

    $this->artisan('budgets:check-thresholds', ['--company' => $this->companyA->id])
        ->assertSuccessful();
    expect(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(2);

    braPostExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '100.00');
    $this->artisan('budgets:check-thresholds', ['--company' => $this->companyA->id])
        ->assertSuccessful();

    expect(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->where('threshold_percent', 80)->count())->toBe(2)
        ->and(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->where('threshold_percent', 90)->count())->toBe(2)
        ->and(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(4);

    braPostExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '100.00');
    $this->artisan('budgets:check-thresholds', ['--company' => $this->companyA->id])
        ->assertSuccessful();

    expect(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->where('threshold_percent', 100)->count())->toBe(2)
        ->and(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(6);

    $this->artisan('budgets:check-thresholds', ['--company' => $this->companyA->id])
        ->assertSuccessful();
    expect(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(6);
});

test('threshold check dry run creates no alerts', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    braPostExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '850.00');

    $this->artisan('budgets:check-thresholds', [
        '--company' => $this->companyA->id,
        '--dry-run' => true,
    ])->assertSuccessful();

    expect(BudgetThresholdAlert::query()->where('budget_id', $budget->id)->count())->toBe(0);
});

test('budget evaluation batches per-line actual queries and keeps multi-line totals accurate', function () {
    $thirdExpenseAccount = Account::factory()->create(['type' => 'expense', 'code' => '51903']);
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
        ['account_id' => $this->otherExpenseAccount->id, 'allocated_amount' => '500.00'],
        ['account_id' => $thirdExpenseAccount->id, 'allocated_amount' => '300.00'],
    ]);
    $budget = $fixture['budget'];

    braPostExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '800.00');
    braPostExpense($this->companyA, $this->fiscalYear, $this->otherExpenseAccount, '450.00');
    braPostExpense($this->companyA, $this->fiscalYear, $thirdExpenseAccount, '150.00');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $evaluation = app(BudgetCommitmentChecker::class)->evaluateBudget($budget->refresh());
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $actualQueries = collect($queries)
        ->filter(fn (array $query): bool => str_contains((string) $query['query'], 'journal_entry_lines'))
        ->count();

    expect($evaluation['lines'])->toHaveCount(3)
        ->and($evaluation['lines'][0]['actual_amount'])->toBe('800.00')
        ->and($evaluation['lines'][1]['actual_amount'])->toBe('450.00')
        ->and($evaluation['lines'][2]['actual_amount'])->toBe('150.00')
        ->and($evaluation['total']['actual_amount'])->toBe('1400.00')
        ->and($evaluation['total']['budget_amount'])->toBe('1800.00')
        ->and($evaluation['total']['utilization_percent'])->toBe('77.78')
        ->and($actualQueries)->toBeLessThanOrEqual(2);
});

test('alerts can be listed, filtered, and acknowledged with company and branch isolation', function () {
    $fixture = braBudget($this->companyA, $this->fiscalYear, 'approved', [
        ['account_id' => $this->expenseAccount->id, 'allocated_amount' => '1000.00'],
    ]);
    $budget = $fixture['budget'];
    $line = $fixture['lines'][0];

    $alert = braAlert($budget, $line, 80, 'main');
    $otherBranchAlert = braAlert($budget, $line, 90, 'branch-b', $this->branchB->id);

    getJson('/api/budget-alerts')->assertOk()->assertJsonCount(2, 'data');
    getJson('/api/budget-alerts?threshold_percent=90')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/budget-alerts?status=open')->assertOk()->assertJsonCount(2, 'data');

    postJson("/api/budget-alerts/{$alert->ulid}/acknowledge")
        ->assertOk()
        ->assertJsonPath('data.status', 'acknowledged')
        ->assertJsonPath('data.acknowledged_by.id', $this->user->id);

    assertDatabaseHas('budget_threshold_alerts', [
        'id' => $alert->id,
        'status' => 'acknowledged',
        'acknowledged_by' => $this->user->id,
    ]);

    postJson("/api/budget-alerts/{$alert->ulid}/acknowledge")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.alert_already_acknowledged');

    Sanctum::actingAs(createCompanyUser($this->companyA, ['budget']), ['*']);
    getJson('/api/budget-alerts')->assertForbidden();

    Sanctum::actingAs(createCompanyUser($this->companyA, ['budget', 'budget.view_alerts']), ['*']);
    getJson('/api/budget-alerts')->assertOk();
    postJson("/api/budget-alerts/{$alert->ulid}/acknowledge")->assertForbidden();

    Sanctum::actingAs(createCompanyUser($this->companyB, braPermissions()), ['*']);
    expect(getJson('/api/budget-alerts')->assertOk()->json('data'))->toBe([]);
    getJson("/api/budget-alerts/{$alert->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $branchAUser = CreatesBranchScopedUser::make($this->branchA->id, braPermissions());
    Sanctum::actingAs($branchAUser, ['*']);
    $branchAList = getJson('/api/budget-alerts')->assertOk()->json('data.*.ulid');
    expect($branchAList)->toContain($alert->ulid)
        ->and($branchAList)->not->toContain($otherBranchAlert->ulid);
    getJson("/api/budget-alerts/{$otherBranchAlert->ulid}")->assertNotFound();
    postJson("/api/budget-alerts/{$otherBranchAlert->ulid}/acknowledge")->assertNotFound();
});
