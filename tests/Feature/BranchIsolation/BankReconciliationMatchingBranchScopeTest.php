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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Baris jurnal yang ditawarkan, dicocokkan otomatis (#2020), dan dicocokkan manual (#2033) mengikuti cabang pengguna.
 * Cabang diambil dari baris jurnal, seperti laporan keuangan; baris lama tanpa cabang mengikuti cabang jurnalnya.
 */
uses(RefreshDatabase::class)->group('branch-isolation');

dataset('pengguna semua cabang rekonsiliasi', ['view_all_branches', 'tanpa cabang']);

dataset('endpoint penaut baris jurnal', ['cocokkan item', 'konfirmasi mutasi', 'tambah item', 'rekonsiliasi baru', 'ubah rekonsiliasi']);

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
    $permissions = ['bank_reconciliation', 'bank_reconciliation.create', 'bank_reconciliation.edit'];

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
        'company_id' => $entryBranch->company_id ?? test()->company->id,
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

/**
 * Tautkan baris jurnal ke rekonsiliasi lewat salah satu endpoint yang menerima `journal_entry_line_id`.
 */
function bmbsLink(string $endpoint, int|string $lineId): TestResponse
{
    $reconciliation = test()->reconciliation;
    $reference = ['journal_entry_line_id' => $lineId];
    $item = [
        ...$reference, 'transaction_date' => '2026-01-15', 'description' => 'Transfer pelanggan', 'debit' => '500.00', 'type' => 'matched',
    ];
    $document = [
        'account_id' => $reconciliation->account_id,
        'fiscal_year_id' => $reconciliation->fiscal_year_id,
        'reconciliation_date' => '2026-01-31',
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
        'statement_balance' => '500.00',
        'book_balance' => '0.00',
        'items' => [$item],
    ];

    return match ($endpoint) {
        'cocokkan item' => postJson(
            test()->url . '/items/' . ($reconciliation->items()->first() ?? bmbsItem())->id . '/match',
            $reference,
        ),
        'konfirmasi mutasi' => postJson(
            test()->url . '/statement-lines/' . ($reconciliation->statementLines()->first() ?? bmbsStatementLine())->ulid . '/confirm-match',
            $reference,
        ),
        'tambah item' => postJson(test()->url . '/items', $item),
        // Satu rekening hanya boleh punya satu rekonsiliasi per periode.
        'rekonsiliasi baru' => postJson('/api/bank-reconciliations', [...$document, 'account_id' => Account::factory()->create()->id]),
        'ubah rekonsiliasi' => putJson(test()->url, $document),
    };
}

/**
 * Id baris jurnal yang sudah tertaut ke item atau mutasi bank.
 *
 * @return list<int>
 */
function bmbsLinkedLineIds(): array
{
    return [
        ...BankReconciliationItem::query()->whereNotNull('journal_entry_line_id')->pluck('journal_entry_line_id')->all(),
        ...BankStatementLine::query()->whereNotNull('matched_journal_entry_line_id')->pluck('matched_journal_entry_line_id')->all(),
    ];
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

test('pengguna satu cabang tidak bisa menautkan baris jurnal cabang lain atau tanpa cabang', function (string $endpoint) {
    $lines = [
        bmbsJournalLine($this->branchB, $this->branchB),
        bmbsJournalLine($this->branchB, null),
        bmbsJournalLine($this->branchA, $this->branchB),
        bmbsJournalLine(null, null),
    ];
    // Baris yang juga gagal validasi tetap 404, supaya pesan 422 tidak membocorkan akun atau status jurnalnya.
    $otherAccount = bmbsJournalLine($this->branchB, $this->branchB);
    $otherAccount->update(['account_id' => Account::factory()->create()->id]);
    bmbsActingAs('satu cabang');

    foreach ([...array_column($lines, 'id'), $otherAccount->id, "0{$lines[0]->id}", "{$lines[0]->id}abc"] as $id) {
        bmbsLink($endpoint, $id)->assertNotFound();
    }

    expect(bmbsLinkedLineIds())->toBe([])
        ->and(BankReconciliation::query()->count())->toBe(1);
})->with('endpoint penaut baris jurnal');

test('pengguna satu cabang tetap bisa menautkan baris jurnal cabangnya', function (string $endpoint) {
    $lines = [
        bmbsJournalLine($this->branchA, $this->branchA),
        bmbsJournalLine($this->branchA, null),
        bmbsJournalLine($this->branchB, $this->branchA),
    ];
    bmbsActingAs('satu cabang');

    foreach ($lines as $line) {
        bmbsLink($endpoint, $line->id)->assertSuccessful();
        expect(bmbsLinkedLineIds())->toContain($line->id);
    }
})->with('endpoint penaut baris jurnal');

test('pemegang view_all_branches dan pengguna tanpa cabang bisa menautkan baris jurnal semua cabang', function (string $endpoint, string $kind) {
    $lines = [bmbsJournalLine($this->branchB, $this->branchB), bmbsJournalLine(null, null)];
    bmbsActingAs($kind);

    foreach ($lines as $line) {
        bmbsLink($endpoint, $line->id)->assertSuccessful();
        expect(bmbsLinkedLineIds())->toContain($line->id);
    }
})->with('endpoint penaut baris jurnal')->with('pengguna semua cabang rekonsiliasi');

test('baris jurnal perusahaan lain tetap 403 dan id yang tidak ada tetap 422', function (string $endpoint) {
    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $foreign = bmbsJournalLine($foreignBranch, $foreignBranch);
    bmbsActingAs('satu cabang');

    bmbsLink($endpoint, $foreign->id)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    bmbsLink($endpoint, 999999)->assertUnprocessable();
    expect(bmbsLinkedLineIds())->toBe([]);
})->with('endpoint penaut baris jurnal');

test('usulan tersimpan yang memakai baris cabang lain tidak bisa dikonfirmasi pengguna satu cabang', function () {
    $statementLine = bmbsStatementLine();
    $url = "{$this->url}/statement-lines/{$statementLine->ulid}/confirm-match";
    $propose = fn (JournalEntryLine $line): bool => $statementLine->update([
        'match_status' => BankStatementLine::MATCH_STATUS_PROPOSED, 'matched_journal_entry_line_id' => $line->id,
    ]);
    $other = bmbsJournalLine($this->branchB, $this->branchB);

    // Usulan seperti ini berasal dari auto-match pemegang view_all_branches; payload konfirmasinya kosong.
    foreach ([$other, bmbsJournalLine(null, null)] as $line) {
        $propose($line);
        bmbsActingAs('satu cabang');
        postJson($url)->assertNotFound();
        expect($statementLine->fresh()->match_status)->toBe(BankStatementLine::MATCH_STATUS_PROPOSED);
    }

    $propose(bmbsJournalLine($this->branchA, null));
    postJson($url)->assertOk()->assertJsonPath('data.match_status', BankStatementLine::MATCH_STATUS_MATCHED);

    $propose($other);
    bmbsActingAs('view_all_branches');
    postJson($url)->assertOk()->assertJsonPath('data.matched_journal_entry_line_id', $other->id);
});

test('rekonsiliasi lama yang sudah memuat baris cabang lain tetap bisa diubah', function () {
    $stored = bmbsJournalLine($this->branchB, $this->branchB);
    $another = bmbsJournalLine($this->branchB, $this->branchB);
    bmbsItem()->update(['journal_entry_line_id' => $stored->id]);
    bmbsActingAs('satu cabang');

    bmbsLink('ubah rekonsiliasi', $stored->id)->assertOk();
    bmbsLink('ubah rekonsiliasi', $another->id)->assertNotFound();
    expect(bmbsLinkedLineIds())->toBe([$stored->id]);
});
