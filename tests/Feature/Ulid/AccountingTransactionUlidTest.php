<?php

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\RecurringJournal;
use App\Models\RecurringJournalLine;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
 */
function accountingTransactionUlidCases(): array
{
    return [
        'journal-entries' => [JournalEntry::class, 'journal_entries', 'journal-entries', 'journal_entry'],
        'recurring-journals' => [RecurringJournal::class, 'recurring_journals', 'recurring-journals', 'recurring_journal'],
        'period-closings' => [PeriodClosing::class, 'period_closings', 'period-closings', 'period_closing'],
        'bank-reconciliations' => [BankReconciliation::class, 'bank_reconciliations', 'bank-reconciliations', 'bank_reconciliation'],
    ];
}

function accountingTransactionUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

function accountingUlidFiscalYear(string $status = 'open'): FiscalYear
{
    return FiscalYear::factory()->create([
        'status' => $status,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
}

/**
 * @return array{0: array<int, array<string, mixed>>, 1: Account, 2: Account}
 */
function accountingUlidBalancedLines(int|float $amount = 1000): array
{
    $debit = Account::factory()->create();
    $credit = Account::factory()->create();

    return [[
        ['account_id' => $debit->id, 'debit' => $amount, 'credit' => 0, 'memo' => 'Debit'],
        ['account_id' => $credit->id, 'debit' => 0, 'credit' => $amount, 'memo' => 'Credit'],
    ], $debit, $credit];
}

foreach (accountingTransactionUlidCases() as $label => [$model, $table, $path, $permission]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create();

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission) {
            accountingTransactionUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            accountingTransactionUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            accountingTransactionUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid pada setiap baris', function () use ($model, $path, $permission) {
            accountingTransactionUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);
        });

        test('lookup koleksi ?id= tanpa path numerik (fallback nonaktif)', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            accountingTransactionUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();

            $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();

            expect(collect($response->json('data'))->pluck('id')->all())->toBe([$record->id])
                ->and(collect($response->json('data'))->pluck('id')->contains($other->id))->toBeFalse();
        });

        test('user tanpa permission ditolak 403 pada index dan show ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = $model::factory()->create();

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });
    });
}

foreach (['journal-entries' => [JournalEntry::class, 'journal_entry'], 'recurring-journals' => [RecurringJournal::class, 'recurring_journal'], 'period-closings' => [PeriodClosing::class, 'period_closing']] as $path => [$model, $permission]) {
    test("ulid {$path} milik perusahaan lain ditolak 403 pada show", function () use ($model, $path, $permission) {
        accountingTransactionUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        getJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test("lookup koleksi {$path}?id= tidak membocorkan id milik perusahaan lain", function () use ($model, $path, $permission) {
        config(['ulid.numeric_route_fallback' => false]);
        accountingTransactionUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        expect(getJson("/api/{$path}?id={$foreign->id}&per_page=50")->assertOk()->json('data'))->toBe([]);
    });
}

describe('JournalEntry via ULID', function () {
    test('store, update, dan destroy memakai ulid; draft terhapus', function () {
        accountingTransactionUlidActor('journal_entry');
        accountingUlidFiscalYear();
        [$lines] = accountingUlidBalancedLines();

        $created = postJson('/api/journal-entries', [
            'entry_date' => '2026-03-10',
            'description' => 'Jurnal penyesuaian Maret',
            'lines' => $lines,
        ])->assertCreated();

        $ulid = $created->json('data.ulid');
        expect($ulid)->toBeString()->toHaveLength(26);

        putJson("/api/journal-entries/{$ulid}", [
            'entry_date' => '2026-03-11',
            'description' => 'Jurnal penyesuaian Maret (revisi)',
            'lines' => $lines,
        ])->assertOk()->assertJsonPath('data.ulid', $ulid)->assertJsonPath('data.description', 'Jurnal penyesuaian Maret (revisi)');

        deleteJson("/api/journal-entries/{$ulid}")->assertNoContent();

        expect(JournalEntry::query()->where('ulid', $ulid)->exists())->toBeFalse();
    });

    test('jurnal posted tidak dapat dihapus lewat ulid', function () {
        accountingTransactionUlidActor('journal_entry');
        $entry = JournalEntry::factory()->create(['status' => 'posted']);

        deleteJson("/api/journal-entries/{$entry->ulid}")->assertForbidden();

        expect(JournalEntry::query()->whereKey($entry->id)->exists())->toBeTrue();
    });

    test('jurnal pada periode terkunci ditolak 422 saat store dan update lewat ulid (guard tutup buku)', function () {
        accountingTransactionUlidActor('journal_entry');
        $fiscalYear = accountingUlidFiscalYear();
        PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'closing_type' => 'monthly',
            'period_year' => 2026,
            'period_month' => 3,
        ]);
        [$lines] = accountingUlidBalancedLines();

        postJson('/api/journal-entries', [
            'entry_date' => '2026-03-15',
            'description' => 'Jurnal di periode terkunci',
            'lines' => $lines,
        ])->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);

        $locked = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'entry_date' => '2026-03-20',
            'status' => 'draft',
        ]);

        putJson("/api/journal-entries/{$locked->ulid}", [
            'entry_date' => '2026-03-21',
            'description' => 'Ubah jurnal terkunci',
            'lines' => $lines,
        ])->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);

        expect($locked->fresh()->description)->toBe($locked->description);
    });
});

describe('RecurringJournal via ULID', function () {
    test('update, execute, dan destroy memakai ulid', function () {
        $this->travelTo('2026-01-15 10:00:00');
        accountingTransactionUlidActor('recurring_journal');
        $fiscalYear = accountingUlidFiscalYear();
        $coaVersion = CoaVersion::factory()->create(['status' => 'active']);
        $debit = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'is_active' => true]);
        $credit = Account::factory()->create(['coa_version_id' => $coaVersion->id, 'is_active' => true]);

        $journal = RecurringJournal::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'auto_post' => true,
            'is_active' => true,
            'next_run_date' => '2026-01-15',
            'end_date' => null,
        ]);
        RecurringJournalLine::factory()->create(['recurring_journal_id' => $journal->id, 'account_id' => $debit->id, 'debit' => 1000, 'credit' => 0]);
        RecurringJournalLine::factory()->create(['recurring_journal_id' => $journal->id, 'account_id' => $credit->id, 'debit' => 0, 'credit' => 1000]);

        putJson("/api/recurring-journals/{$journal->ulid}", [
            'name' => 'Akrual Bulanan',
            'description_template' => 'Akrual bulanan {MM}/{YYYY}',
            'fiscal_year_id' => $fiscalYear->id,
            'frequency' => 'monthly',
            'next_run_date' => '2026-01-15',
            'auto_post' => true,
            'is_active' => true,
            'lines' => [
                ['account_id' => $debit->id, 'debit' => 1000, 'credit' => 0, 'memo' => 'Debit'],
                ['account_id' => $credit->id, 'debit' => 0, 'credit' => 1000, 'memo' => 'Credit'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.ulid', $journal->ulid)
            ->assertJsonPath('data.name', 'Akrual Bulanan');

        postJson("/api/recurring-journals/{$journal->ulid}/execute")
            ->assertCreated()
            ->assertJsonPath('data.status', 'posted');

        expect(JournalEntry::query()->where('source_id', $journal->id)->where('journal_type', 'recurring')->exists())->toBeTrue();

        deleteJson("/api/recurring-journals/{$journal->ulid}")->assertSuccessful();

        expect(RecurringJournal::query()->whereKey($journal->id)->exists())->toBeFalse();
    });

    test('execute lewat id numerik ditolak 404 saat fallback nonaktif', function () {
        config(['ulid.numeric_route_fallback' => false]);
        accountingTransactionUlidActor('recurring_journal');
        $journal = RecurringJournal::factory()->create();

        postJson("/api/recurring-journals/{$journal->id}/execute")->assertNotFound();
    });
});

describe('PeriodClosing via ULID', function () {
    test('close lalu reopen memakai ulid dan mengunci/membuka periode', function () {
        accountingTransactionUlidActor('period_closing');
        $fiscalYear = accountingUlidFiscalYear();
        $closing = PeriodClosing::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'closing_type' => 'monthly',
            'period_year' => 2026,
            'period_month' => 5,
            'status' => 'draft',
        ]);

        postJson("/api/period-closings/{$closing->ulid}/close")
            ->assertOk()
            ->assertJsonPath('data.ulid', $closing->ulid)
            ->assertJsonPath('data.status', 'closed');

        $guard = app(AssertPeriodOpenForPostingAction::class);
        expect($guard->isLocked($fiscalYear->id, Carbon::parse('2026-05-10')))->toBeTrue();

        postJson("/api/period-closings/{$closing->ulid}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'reopened');

        expect($guard->isLocked($fiscalYear->id, Carbon::parse('2026-05-10')))->toBeFalse();
    });

    test('close dan reopen lewat id numerik ditolak 404 saat fallback nonaktif', function () {
        config(['ulid.numeric_route_fallback' => false]);
        accountingTransactionUlidActor('period_closing');
        $closing = PeriodClosing::factory()->create();

        postJson("/api/period-closings/{$closing->id}/close")->assertNotFound();
        postJson("/api/period-closings/{$closing->id}/reopen")->assertNotFound();
    });

    test('close dan reopen periode perusahaan lain ditolak 403 lewat ulid', function () {
        accountingTransactionUlidActor('period_closing');
        $foreign = PeriodClosing::factory()->create(['company_id' => Company::factory()->create()->id]);

        postJson("/api/period-closings/{$foreign->ulid}/close")->assertForbidden();
        postJson("/api/period-closings/{$foreign->ulid}/reopen")->assertForbidden();

        expect($foreign->fresh()->status)->toBe('draft');
    });

    test('aksi close tanpa permission edit ditolak 403', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['period_closing']), ['*']);
        $closing = PeriodClosing::factory()->create();

        postJson("/api/period-closings/{$closing->ulid}/close")->assertForbidden();
    });
});

describe('BankReconciliation via ULID', function () {
    test('auto-match, match item, unmatch, dan complete memakai ulid sedangkan item tetap numerik', function () {
        accountingTransactionUlidActor('bank_reconciliation');
        $account = Account::factory()->create();
        $fiscalYear = accountingUlidFiscalYear();
        $reconciliation = BankReconciliation::factory()->create([
            'account_id' => $account->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'difference' => 0,
        ]);
        $item = BankReconciliationItem::factory()->create([
            'bank_reconciliation_id' => $reconciliation->id,
            'debit' => 500,
            'credit' => 0,
            'is_reconciled' => false,
            'journal_entry_line_id' => null,
            'transaction_date' => '2026-01-15',
        ]);
        $entry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'posted',
            'entry_date' => '2026-01-15',
        ]);
        $line = JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'debit' => 500,
            'credit' => 0,
        ]);

        getJson("/api/bank-reconciliations/{$reconciliation->ulid}/unmatched-journal-lines")->assertOk();

        postJson("/api/bank-reconciliations/{$reconciliation->ulid}/items/{$item->id}/match", ['journal_entry_line_id' => $line->id])
            ->assertOk()
            ->assertJsonPath('data.is_reconciled', true);

        postJson("/api/bank-reconciliations/{$reconciliation->ulid}/items/{$item->id}/unmatch")
            ->assertOk()
            ->assertJsonPath('data.is_reconciled', false);

        postJson("/api/bank-reconciliations/{$reconciliation->ulid}/auto-match")
            ->assertOk()
            ->assertJsonPath('matched', 1);

        expect($item->fresh()->is_reconciled)->toBeTrue();

    });

    test('complete memakai ulid ketika selisih nol', function () {
        accountingTransactionUlidActor('bank_reconciliation');
        $reconciliation = BankReconciliation::factory()->create(['difference' => 0, 'status' => 'in_progress']);

        postJson("/api/bank-reconciliations/{$reconciliation->ulid}/complete")
            ->assertOk()
            ->assertJsonPath('data.ulid', $reconciliation->ulid)
            ->assertJsonPath('data.status', 'completed');
    });

    test('update dan destroy memakai ulid, aksi lewat id numerik ditolak 404 saat fallback nonaktif', function () {
        accountingTransactionUlidActor('bank_reconciliation');
        $reconciliation = BankReconciliation::factory()->create(['status' => 'in_progress']);

        config(['ulid.numeric_route_fallback' => false]);
        postJson("/api/bank-reconciliations/{$reconciliation->id}/auto-match")->assertNotFound();
        deleteJson("/api/bank-reconciliations/{$reconciliation->id}")->assertNotFound();

        putJson("/api/bank-reconciliations/{$reconciliation->ulid}", [
            'account_id' => $reconciliation->account_id,
            'fiscal_year_id' => $reconciliation->fiscal_year_id,
            'reconciliation_date' => '2026-01-31',
            'period_start' => '2026-01-01',
            'period_end' => '2026-01-31',
            'statement_balance' => 5000,
            'book_balance' => 5000,
            'reconciled_balance' => 5000,
            'difference' => 0,
            'status' => 'in_progress',
            'notes' => 'Catatan revisi',
        ])
            ->assertOk()
            ->assertJsonPath('data.ulid', $reconciliation->ulid);

        deleteJson("/api/bank-reconciliations/{$reconciliation->ulid}")->assertNoContent();

        expect(BankReconciliation::query()->whereKey($reconciliation->id)->exists())->toBeFalse();
    });

    test('aksi edit tanpa permission edit ditolak 403', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['bank_reconciliation']), ['*']);
        $reconciliation = BankReconciliation::factory()->create();

        postJson("/api/bank-reconciliations/{$reconciliation->ulid}/auto-match")->assertForbidden();
    });
});

test('NotificationTargetUrlUlidMigrator mengonversi url transaksi akuntansi ke ulid', function () {
    $cases = [
        '/journal-entries' => JournalEntry::factory()->create(),
        '/recurring-journals' => RecurringJournal::factory()->create(),
        '/period-closings' => PeriodClosing::factory()->create(),
        '/bank-reconciliations' => BankReconciliation::factory()->create(),
    ];

    foreach ($cases as $prefix => $record) {
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\GenericAppNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => json_encode(['target_url' => "{$prefix}/{$record->id}"], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-accounting-' . $notificationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(4);

    $urls = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    foreach ($cases as $prefix => $record) {
        expect($urls)->toContain("{$prefix}/{$record->ulid}");
    }
});
