<?php

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('general-ledger-report');

beforeEach(function () {
    $this->user = createTestUserWithPermissions(['general_ledger_report']);
    Sanctum::actingAs($this->user, ['*']);
});

function postedLedgerLine(string $date = '2026-01-15', string $journalType = 'general'): array
{
    $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);
    $account = Account::factory()->create(['code' => '1010', 'name' => 'Cash']);
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $date,
        'status' => 'posted',
        'journal_type' => $journalType,
        'description' => 'Posted ledger entry',
    ]);
    JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $account->id, 'debit' => 1000, 'credit' => 0, 'memo' => 'Cash debit']);

    return [$fiscalYear, $account];
}

test('it can get general ledger report for an account', function () {
    [$fiscalYear, $account] = postedLedgerLine();

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&start_date=2026-01-01&end_date=2026-01-31")
        ->assertOk()
        ->assertJsonPath('data.0.account_name', 'Cash')
        ->assertJsonPath('data.0.running_balance', 1000)
        ->assertJsonPath('summary.total_debit', 1000)
        ->assertJsonPath('summary.total_credit', 0)
        ->assertJsonPath('summary.closing_balance', 1000);
});

test('it filters by date range', function () {
    [$fiscalYear, $account] = postedLedgerLine('2026-01-15');
    $entry = JournalEntry::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'entry_date' => '2026-02-15', 'status' => 'posted']);
    JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'account_id' => $account->id, 'debit' => 2000, 'credit' => 0]);

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&start_date=2026-02-01&end_date=2026-02-28")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.debit', 2000);
});

test('it filters by journal type', function () {
    [$fiscalYear, $account] = postedLedgerLine('2026-01-15', 'recurring');

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&start_date=2026-01-01&end_date=2026-01-31&journal_type=recurring")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('it paginates rows and keeps running balance across pages', function () {
    $fiscalYear = FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $account = Account::factory()->create(['code' => '1010', 'name' => 'Cash']);

    foreach (range(1, 18) as $index) {
        $entry = JournalEntry::factory()->create([
            'fiscal_year_id' => $fiscalYear->id,
            'entry_date' => sprintf('2026-01-%02d', $index),
            'status' => 'posted',
            'description' => "Posted ledger entry {$index}",
        ]);
        JournalEntryLine::factory()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $account->id,
            'debit' => 100,
            'credit' => 0,
        ]);
    }

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&per_page=5&page=1")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 5)
        ->assertJsonPath('meta.total', 18)
        ->assertJsonPath('meta.last_page', 4)
        ->assertJsonPath('meta.from', 1)
        ->assertJsonPath('meta.to', 5)
        ->assertJsonPath('data.4.running_balance', 500);

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&per_page=5&page=2")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.from', 6)
        ->assertJsonPath('meta.to', 10)
        ->assertJsonPath('data.0.running_balance', 600)
        ->assertJsonPath('data.4.running_balance', 1000);

    getJson("/api/reports/general-ledger?fiscal_year_id={$fiscalYear->id}&account_id={$account->id}&per_page=5&page=4")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.last_page', 4)
        ->assertJsonPath('meta.from', 16)
        ->assertJsonPath('meta.to', 18)
        ->assertJsonPath('data.2.running_balance', 1800);
});

test('it can export general ledger report', function () {
    [$fiscalYear, $account] = postedLedgerLine();

    $response = postJson('/api/reports/general-ledger/export', [
        'fiscal_year_id' => $fiscalYear->id,
        'account_id' => $account->id,
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-31',
    ])->assertOk()->assertJsonStructure(['url', 'filename']);

    expect($response->json('filename'))->toEndWith('.xlsx');
});

test('it returns 403 without general_ledger_report permission', function () {
    $user = createTestUserWithPermissions([]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/reports/general-ledger')->assertForbidden();
});
