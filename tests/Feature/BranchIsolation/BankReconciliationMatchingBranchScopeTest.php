<?php

use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Baris jurnal yang ditawarkan dan dicocokkan otomatis mengikuti cabang pengguna (#2020). Cabang diambil dari baris
 * jurnal, seperti laporan keuangan; baris lama tanpa cabang mengikuti cabang jurnalnya.
 */
uses(RefreshDatabase::class)->group('branch-isolation');

dataset('pengguna semua cabang rekonsiliasi', ['view_all_branches', 'tanpa cabang']);

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->account = Account::factory()->create();
    $this->reconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $this->branchA->id,
        'fiscal_year_id' => FiscalYear::factory()->create([
            'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open',
        ])->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
        'reconciliation_date' => '2026-01-31',
        'status' => 'in_progress',
    ]);
    $this->url = "/api/bank-reconciliations/{$this->reconciliation->ulid}";
});

function bmbsActingAs(string $kind): void
{
    $permissions = ['bank_reconciliation', 'bank_reconciliation.edit'];

    Sanctum::actingAs(match ($kind) {
        'satu cabang' => CreatesBranchScopedUser::make(test()->branchA->id, $permissions),
        'view_all_branches' => CreatesBranchScopedUser::make(test()->branchA->id, $permissions, ['view_all_branches']),
        'tanpa cabang' => createCompanyUser(test()->company, $permissions),
    });
}

/**
 * Baris debit pada rekening bank rekonsiliasi, dari jurnal terposting.
 */
function bmbsJournalLine(?Branch $entryBranch, ?Branch $lineBranch, string $amount = '500.00'): JournalEntryLine
{
    $entry = JournalEntry::factory()->create([
        'company_id' => test()->company->id,
        'branch_id' => $entryBranch?->id,
        'fiscal_year_id' => test()->reconciliation->fiscal_year_id,
        'status' => 'posted',
        'entry_date' => '2026-01-15',
        'reference' => 'TRF-2026-0115',
    ]);

    return JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => test()->account->id,
        'branch_id' => $lineBranch?->id,
        'debit' => $amount,
    ]);
}

function bmbsItem(): BankReconciliationItem
{
    return BankReconciliationItem::factory()->create([
        'bank_reconciliation_id' => test()->reconciliation->id,
        'transaction_date' => '2026-01-15',
        'reference' => 'TRF-2026-0115',
        'debit' => '500.00',
        'credit' => 0,
    ]);
}

function bmbsStatementLine(): BankStatementLine
{
    $context = [
        'company_id' => test()->company->id,
        'bank_reconciliation_id' => test()->reconciliation->id,
        'bank_account_id' => test()->account->id,
    ];
    $import = BankStatementImport::query()->create([
        ...$context,
        'driver' => BankStatementImport::DRIVER_STANDARD_CSV,
        'file_path' => 'banking/statements/mutasi-januari.csv',
        'original_filename' => 'mutasi-januari.csv',
        'imported_by_user_id' => test()->reconciliation->created_by,
    ]);

    return BankStatementLine::query()->create([
        ...$context,
        'bank_statement_import_id' => $import->id,
        'transaction_date' => '2026-01-15',
        'description' => 'Setoran pelanggan',
        'debit_amount' => '0.00',
        'credit_amount' => '700.00',
        'net_amount' => '700.00',
        'line_hash' => hash('sha256', 'mutasi-januari-1'),
        'match_status' => BankStatementLine::MATCH_STATUS_UNMATCHED,
    ]);
}

/**
 * @return list<int>
 */
function bmbsOfferedLineIds(string $query = ''): array
{
    return collect(getJson(test()->url . "/unmatched-journal-lines{$query}")->assertOk()->json('data'))
        ->pluck('id')->sort()->values()->all();
}

test('pengguna satu cabang hanya ditawari baris jurnal cabangnya', function () {
    $own = bmbsJournalLine($this->branchA, $this->branchA);
    $ownWithoutLineBranch = bmbsJournalLine($this->branchA, null);
    $ownInOtherBranchJournal = bmbsJournalLine($this->branchB, $this->branchA);
    bmbsJournalLine($this->branchB, $this->branchB);
    bmbsJournalLine($this->branchB, null);
    bmbsJournalLine($this->branchA, $this->branchB);
    bmbsJournalLine(null, null);
    $expected = [$own->id, $ownWithoutLineBranch->id, $ownInOtherBranchJournal->id];
    bmbsActingAs('satu cabang');

    expect(bmbsOfferedLineIds())->toBe($expected)
        ->and(bmbsOfferedLineIds('?search=TRF-2026'))->toBe($expected)
        ->and(bmbsOfferedLineIds("?branch_id={$this->branchB->id}"))->toBe($expected);
});

test('pemegang view_all_branches dan pengguna tanpa cabang ditawari baris jurnal semua cabang', function (string $kind) {
    $lines = [
        bmbsJournalLine($this->branchA, $this->branchA),
        bmbsJournalLine($this->branchB, $this->branchB),
        bmbsJournalLine(null, null),
    ];
    bmbsActingAs($kind);

    expect(bmbsOfferedLineIds())->toBe(array_column($lines, 'id'));
})->with('pengguna semua cabang rekonsiliasi');

test('auto-match pengguna satu cabang tidak memakai baris jurnal cabang lain', function () {
    $item = bmbsItem();
    $statementLine = bmbsStatementLine();
    foreach (['500.00', '700.00'] as $amount) {
        bmbsJournalLine($this->branchB, $this->branchB, $amount);
        bmbsJournalLine($this->branchA, $this->branchB, $amount);
        bmbsJournalLine(null, null, $amount);
    }
    bmbsActingAs('satu cabang');

    postJson("{$this->url}/auto-match")->assertOk()
        ->assertJsonPath('matched', 0)->assertJsonPath('proposed', 0)->assertJsonPath('unmatched', 2);
    expect($item->fresh()->journal_entry_line_id)->toBeNull()
        ->and($item->fresh()->is_reconciled)->toBeFalse()
        ->and($statementLine->fresh()->matched_journal_entry_line_id)->toBeNull();

    // Baris cabang lain yang sama persis dan lebih dulu dibuat tidak menghalangi baris cabangnya sendiri.
    $ownForItem = bmbsJournalLine($this->branchA, $this->branchA, '500.00');
    $ownForStatement = bmbsJournalLine($this->branchA, null, '700.00');

    postJson("{$this->url}/auto-match")->assertOk()->assertJsonPath('unmatched', 0);
    expect($item->fresh()->journal_entry_line_id)->toBe($ownForItem->id)
        ->and($statementLine->fresh()->matched_journal_entry_line_id)->toBe($ownForStatement->id);
});

test('auto-match pemegang view_all_branches dan pengguna tanpa cabang memakai baris semua cabang', function (string $kind) {
    $item = bmbsItem();
    $statementLine = bmbsStatementLine();
    $forItem = bmbsJournalLine($this->branchB, $this->branchB, '500.00');
    $forStatement = bmbsJournalLine($this->branchB, $this->branchB, '700.00');
    bmbsActingAs($kind);

    postJson("{$this->url}/auto-match")->assertOk()->assertJsonPath('unmatched', 0);
    expect($item->fresh()->journal_entry_line_id)->toBe($forItem->id)
        ->and($statementLine->fresh()->matched_journal_entry_line_id)->toBe($forStatement->id);
})->with('pengguna semua cabang rekonsiliasi');
