<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\AssetDepreciationRun;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\RecurringJournal;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('journal-entries');

const REVERSAL_PERMISSIONS = ['journal_entry', 'posting_journal.edit'];

beforeEach(function () {
    $this->travelTo('2026-06-15 10:00:00');

    $this->fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'status' => 'open',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'status' => 'active']);
    $account = fn (string $code, string $type): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'is_active' => true,
    ]);
    $this->expense = $account('52000', 'expense');
    $this->cash = $account('11110', 'asset');
    $account(InterBranchClearingService::CLEARING_CODE, 'asset');

    Sanctum::actingAs(createTestUserWithPermissions(REVERSAL_PERMISSIONS));

    $this->journal = fn (array $attributes = [], ?array $lines = null): JournalEntry => app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-10',
        'description' => 'Biaya sewa kantor',
        'status' => 'posted',
        'lines' => $lines ?? [
            ['account_id' => $this->expense->id, 'debit' => '1250000.55', 'credit' => 0, 'memo' => 'Sewa Maret'],
            ['account_id' => $this->cash->id, 'debit' => 0, 'credit' => '1250000.55'],
        ],
        ...$attributes,
    ]);
});

/**
 * Baris jurnal dengan debit dan kredit ditukar bila $swap, untuk dibandingkan persis dengan jurnal lain.
 *
 * @return list<array<string, mixed>>
 */
function reversalLines(JournalEntry $entry, bool $swap = false): array
{
    return $entry->lines()->orderBy('id')->get()->map(fn ($line): array => [
        'account_id' => $line->account_id,
        'branch_id' => $line->branch_id,
        'department_id' => $line->department_id,
        'project_id' => $line->project_id,
        'project_task_id' => $line->project_task_id,
        'debit' => $swap ? $line->credit : $line->debit,
        'credit' => $swap ? $line->debit : $line->credit,
        'memo' => $line->memo,
    ])->all();
}

function reverseJournal(JournalEntry $entry, array $payload = [], array $headers = [])
{
    return postJson("/api/journal-entries/{$entry->ulid}/reverse", $payload, $headers);
}

test('reversing posts a balanced mirror entry linked to the unchanged original', function () {
    $original = ($this->journal)();
    $before = $original->fresh()->toArray();

    $response = reverseJournal($original, ['reversal_date' => '2026-04-01', 'reason' => 'Salah akun'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.entry_date', '2026-04-01')
        ->assertJsonPath('data.reference', $original->entry_number)
        ->assertJsonPath('data.reverses.ulid', $original->ulid)
        ->assertJsonPath('data.can_be_reversed', false);

    $reversal = JournalEntry::query()->where('ulid', $response->json('data.ulid'))->sole();

    expect($reversal->isBalanced())->toBeTrue()
        ->and(reversalLines($reversal))->toBe(reversalLines($original, swap: true))
        ->and($reversal->source_type)->toBe(JournalEntry::class)
        ->and($reversal->source_id)->toBe($original->id)
        ->and($reversal->journal_type)->toBe('general')
        ->and($reversal->company_id)->toBe($original->company_id)
        ->and($reversal->posted_by)->toBe(auth()->id())
        ->and($original->fresh()->toArray())->toBe($before);

    $activity = Activity::query()->where('event', 'reversed')->sole();

    expect($activity->subject_type)->toBe(JournalEntry::class)
        ->and($activity->subject_id)->toBe($original->id)
        ->and($activity->causer_id)->toBe(auth()->id())
        ->and($activity->properties['reversal_entry_number'])->toBe($reversal->entry_number)
        ->and($activity->properties['reason'])->toBe('Salah akun');
});

test('reversal keeps branch, department, project and clearing lines, even for a closed project', function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    [$branchA, $branchB] = Branch::factory()->count(2)->create(['company_id' => $company->id])->all();
    $project = Project::factory()->create(['branch_id' => $branchA->id, 'status' => 'active']);
    $task = ProjectTask::factory()->create(['project_id' => $project->id]);

    $original = ($this->journal)(['branch_id' => $branchA->id], [
        [
            'account_id' => $this->expense->id,
            'branch_id' => $branchA->id,
            'department_id' => Department::factory()->create()->id,
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'debit' => 500000,
            'credit' => 0,
            'memo' => str_repeat('m', 255),
        ],
        ['account_id' => $this->cash->id, 'branch_id' => $branchB->id, 'debit' => 0, 'credit' => 500000],
    ]);
    $project->update(['status' => 'completed']);

    $ulid = reverseJournal($original)->assertCreated()->json('data.ulid');
    $reversal = JournalEntry::query()->where('ulid', $ulid)->sole();

    expect($original->lines()->count())->toBe(4)
        ->and(reversalLines($reversal))->toBe(reversalLines($original, swap: true))
        ->and($reversal->branch_id)->toBe($branchA->id);
});

test('reversal date defaults to today, or to the journal date when that is later', function (string $entryDate, string $expected) {
    reverseJournal(($this->journal)(['entry_date' => $entryDate]))
        ->assertCreated()
        ->assertJsonPath('data.entry_date', $expected);
})->with([
    'jurnal lampau' => ['2026-03-10', '2026-06-15'],
    'jurnal bertanggal nanti' => ['2026-08-20', '2026-08-20'],
]);

test('reversal description follows the request locale', function (string $locale, string $prefix) {
    $original = ($this->journal)();

    reverseJournal($original, ['reason' => 'Salah akun'], ['X-Locale' => $locale])
        ->assertCreated()
        ->assertJsonPath('data.description', "{$prefix} {$original->entry_number}: Salah akun");
})->with([['en', 'Reversal'], ['id', 'Pembalik']]);

test('a journal can only be reversed once and its reversal cannot be reversed', function () {
    $original = ($this->journal)();
    getJson("/api/journal-entries/{$original->ulid}")
        ->assertOk()
        ->assertJsonPath('data.can_be_reversed', true)
        ->assertJsonPath('data.reversed_by', null);

    $number = reverseJournal($original)->assertCreated()->json('data.entry_number');
    $reversal = JournalEntry::query()->where('entry_number', $number)->sole();

    reverseJournal($original)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'journal_entry.already_reversed')
        ->assertJsonPath('message', "This journal entry has already been reversed by {$number}.");
    reverseJournal($reversal)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'journal_entry.reversal_not_reversible');

    getJson("/api/journal-entries/{$original->ulid}")
        ->assertOk()
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.can_be_reversed', false)
        ->assertJsonPath('data.reversed_by.entry_number', $number);

    expect(JournalEntry::query()->count())->toBe(2);
});

test('draft and void journals are rejected', function (string $status) {
    $original = ($this->journal)();
    $original->update(['status' => $status]);

    reverseJournal($original)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'journal_entry.not_posted');

    expect(JournalEntry::query()->count())->toBe(1);
})->with(['draft', 'void']);

test('journals owned by another document or module are rejected', function (array $attributes) {
    $original = ($this->journal)($attributes);

    reverseJournal($original)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'journal_entry.not_manual');
    getJson("/api/journal-entries/{$original->ulid}")->assertOk()->assertJsonPath('data.can_be_reversed', false);

    expect(JournalEntry::query()->count())->toBe(1);
})->with([
    'dokumen sumber' => [['journal_type' => 'system', 'source_type' => CustomerInvoice::class, 'source_id' => 1]],
    'jurnal sistem tanpa dokumen' => [['journal_type' => 'system']],
    'jurnal berulang' => [['journal_type' => 'recurring', 'source_type' => RecurringJournal::class, 'source_id' => 1]],
]);

test('a depreciation journal is rejected although it has no source type', function () {
    $original = ($this->journal)();
    AssetDepreciationRun::factory()->create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'journal_entry_id' => $original->id,
    ]);

    reverseJournal($original)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'journal_entry.not_manual');
});

test('a reversal date in a closed period or fiscal year is rejected on the reversal_date field', function () {
    $original = ($this->journal)();
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 5,
    ]);

    reverseJournal($original, ['reversal_date' => '2026-05-20'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reversal_date' => __('period_closings.posting_locked', ['date' => '2026-05-20'])]);
    reverseJournal($original, ['reversal_date' => '2027-01-05'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reversal_date' => __('journal_entry.fiscal_year_missing')]);

    $this->fiscalYear->update(['status' => 'closed']);
    reverseJournal($original, ['reversal_date' => '2026-06-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reversal_date' => __('journal_entry.fiscal_year_closed')]);

    expect(JournalEntry::query()->count())->toBe(1)
        ->and(Activity::query()->where('event', 'reversed')->exists())->toBeFalse();
});

test('invalid reversal input is rejected', function (array $payload, string $field) {
    reverseJournal(($this->journal)(), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(JournalEntry::query()->count())->toBe(1);
})->with([
    'sebelum tanggal jurnal' => [['reversal_date' => '2026-03-09'], 'reversal_date'],
    'bukan tanggal' => [['reversal_date' => 'kemarin'], 'reversal_date'],
    'alasan terlalu panjang' => [['reason' => str_repeat('a', 181)], 'reason'],
]);

test('reversing needs the posting permission, not just journal entry permissions', function () {
    $original = ($this->journal)();
    Sanctum::actingAs(createTestUserWithPermissions(['journal_entry', 'journal_entry.create', 'journal_entry.edit']));

    reverseJournal($original)->assertForbidden()->assertJsonPath('error_code', 'permission.denied');

    expect(JournalEntry::query()->count())->toBe(1);
});

test('a journal of another company is rejected', function () {
    $original = ($this->journal)();
    Sanctum::actingAs(createCompanyUser(Company::factory()->create(), REVERSAL_PERMISSIONS));

    reverseJournal($original)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(JournalEntry::query()->count())->toBe(1);
});

test('a single-branch user can only reverse journals of their own branch', function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    [$own, $other] = Branch::factory()->count(2)->create(['company_id' => $company->id])->all();
    $journals = collect([$own, $other, null])->map(
        fn (?Branch $branch): JournalEntry => ($this->journal)(['branch_id' => $branch?->id]),
    );
    Sanctum::actingAs(CreatesBranchScopedUser::make($own->id, REVERSAL_PERMISSIONS));

    // Tanggal sebelum jurnal tetap 404, supaya tanggal jurnal cabang lain tidak bisa ditebak dari 422.
    reverseJournal($journals[1], ['reversal_date' => '2026-01-01'])->assertNotFound();
    reverseJournal($journals[2])->assertNotFound();
    reverseJournal($journals[0])->assertCreated()->assertJsonPath('data.branch.id', $own->id);

    expect(JournalEntry::query()->count())->toBe(4);
});
