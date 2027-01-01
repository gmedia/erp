<?php

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('journal-entries');

describe('Journal Entry API Endpoints', function () {
    beforeEach(function () {
        // Create user with all journal entry permissions
        $user = createTestUserWithPermissions([
            'journal_entry',
            'journal_entry.create',
            'journal_entry.edit',
            'journal_entry.delete',
        ]);
        actingAs($user);
    });

    test('index returns paginated journal entries', function () {
        JournalEntry::factory()->count(15)->create();

        $response = getJson('/api/journal-entries?per_page=10');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'entry_number',
                        'entry_date',
                        'reference',
                        'description',
                        'status',
                        'total_debit',
                        'total_credit',
                        'created_by' => ['id', 'name'],
                    ],
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                ],
            ]);

        expect($response->json('meta.total'))->toBe(15)
            ->and($response->json('meta.per_page'))->toBe(10)
            ->and($response->json('data'))->toHaveCount(10);
    });

    test('index total_debit and total_credit reflect line totals (V8-26)', function () {
        $entry = JournalEntry::factory()->create();
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'debit' => 500, 'credit' => 0]);
        JournalEntryLine::factory()->create(['journal_entry_id' => $entry->id, 'debit' => 0, 'credit' => 500]);

        $response = getJson('/api/journal-entries?per_page=10');
        $response->assertOk();

        $row = collect($response->json('data'))->firstWhere('id', $entry->id);
        expect((float) $row['total_debit'])->toBe(500.0)
            ->and((float) $row['total_credit'])->toBe(500.0);
    });

    test('index can sort by total_credit (V8-26)', function () {
        $small = JournalEntry::factory()->create(['entry_date' => '2026-01-05']);
        JournalEntryLine::factory()->create(['journal_entry_id' => $small->id, 'debit' => 0, 'credit' => 100]);
        $large = JournalEntry::factory()->create(['entry_date' => '2026-01-06']);
        JournalEntryLine::factory()->create(['journal_entry_id' => $large->id, 'debit' => 0, 'credit' => 900]);

        $response = getJson('/api/journal-entries?sort_by=total_credit&sort_direction=desc');
        $response->assertOk();

        expect($response->json('data.0.id'))->toBe($large->id)
            ->and($response->json('data.1.id'))->toBe($small->id);
    });

    test('store creates journal entry with lines', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $data = [
            'entry_date' => '2023-01-15',
            'description' => 'Opening Balance',
            'reference' => 'REF-001',
            'lines' => [
                [
                    'account_id' => $account1->id,
                    'debit' => 1000,
                    'credit' => 0,
                    'memo' => 'Debit Line',
                ],
                [
                    'account_id' => $account2->id,
                    'debit' => 0,
                    'credit' => 1000,
                    'memo' => 'Credit Line',
                ],
            ],
        ];

        $response = postJson('/api/journal-entries', $data);

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => ['id', 'entry_number', 'lines'],
            ]);

        $entry = JournalEntry::first();
        expect($entry->description)->toBe('Opening Balance');
        expect($entry->lines)->toHaveCount(2);

        assertDatabaseHas('journal_entries', ['description' => 'Opening Balance']);
        assertDatabaseHas('journal_entry_lines', ['account_id' => $account1->id, 'debit' => 1000]);
    });

    test('update modifies journal entry', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $journalEntry = JournalEntry::factory()->create([
            'entry_date' => '2023-01-10',
            'fiscal_year_id' => $fiscalYear->id,
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $data = [
            'entry_date' => '2023-01-20',
            'description' => 'Updated Description',
            'lines' => [
                [
                    'account_id' => $account1->id,
                    'debit' => 500,
                    'credit' => 0,
                ],
                [
                    'account_id' => $account2->id,
                    'debit' => 0,
                    'credit' => 500,
                ],
            ],
        ];

        $response = putJson("/api/journal-entries/{$journalEntry->id}", $data);

        $response->assertOk();

        $journalEntry->refresh();
        expect($journalEntry->description)->toBe('Updated Description');
        expect($journalEntry->total_debit)->toBe(500.0);
    });

    test('store rejects a line that has both debit and credit', function () {
        FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $response = postJson('/api/journal-entries', [
            'entry_date' => '2023-01-15',
            'description' => 'Dua sisi',
            'lines' => [
                ['account_id' => $account1->id, 'debit' => 100, 'credit' => 100],
                ['account_id' => $account2->id, 'debit' => 0, 'credit' => 0],
            ],
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['lines']);
        expect($response->json('errors.lines.0'))->toBe(__('journal_entry.line_one_side_only'));
        assertDatabaseMissing('journal_entries', ['description' => 'Dua sisi']);
    });

    test('store rejects a line with zero debit and zero credit', function () {
        FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $response = postJson('/api/journal-entries', [
            'entry_date' => '2023-01-15',
            'description' => 'Baris nol',
            'lines' => [
                ['account_id' => $account1->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $account2->id, 'debit' => 0, 'credit' => 0],
            ],
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['lines']);
        expect($response->json('errors.lines.0'))->toBe(__('journal_entry.line_amount_required'));
        assertDatabaseMissing('journal_entries', ['description' => 'Baris nol']);
    });

    test('update rejects a line that has both debit and credit', function () {
        $fiscalYear = FiscalYear::factory()->create([
            'status' => 'open',
            'start_date' => '2023-01-01',
            'end_date' => '2023-12-31',
        ]);
        $journalEntry = JournalEntry::factory()->create([
            'entry_date' => '2023-01-10',
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'draft',
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $response = putJson("/api/journal-entries/{$journalEntry->id}", [
            'entry_date' => '2023-01-20',
            'description' => 'Update dua sisi',
            'lines' => [
                ['account_id' => $account1->id, 'debit' => 50, 'credit' => 50],
                ['account_id' => $account2->id, 'debit' => 0, 'credit' => 0],
            ],
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['lines']);
        expect($journalEntry->fresh()->description)->not->toBe('Update dua sisi');
    });

    test('update moves draft to another fiscal year and renumbers its entry number series', function () {
        $fy2027 = FiscalYear::factory()->create([
            'name' => '2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'status' => 'open',
        ]);
        $fy2026 = FiscalYear::factory()->create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $journalEntry = JournalEntry::factory()->create([
            'entry_date' => '2027-01-10',
            'fiscal_year_id' => $fy2027->id,
            'entry_number' => 'JV-2027-00001',
            'status' => 'draft',
        ]);
        $account1 = Account::factory()->create();
        $account2 = Account::factory()->create();

        $response = putJson("/api/journal-entries/{$journalEntry->id}", [
            'entry_date' => '2026-12-15',
            'description' => 'Pindah tahun fiskal',
            'lines' => [
                ['account_id' => $account1->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $account2->id, 'debit' => 0, 'credit' => 500],
            ],
        ]);

        $response->assertOk();
        $journalEntry->refresh();

        expect($journalEntry->fiscal_year_id)->toBe($fy2026->id)
            ->and($journalEntry->entry_number)->toStartWith('JV-2026-');
    });

    test('destroy deletes journal entry', function () {
        $journalEntry = JournalEntry::factory()->create(['status' => 'draft']);

        $response = deleteJson("/api/journal-entries/{$journalEntry->id}");

        $response->assertNoContent();

        assertDatabaseMissing('journal_entries', ['id' => $journalEntry->id]);
    });

    test('cannot delete posted journal entry', function () {
        $journalEntry = JournalEntry::factory()->create(['status' => 'posted']);

        $response = deleteJson("/api/journal-entries/{$journalEntry->id}");

        $response->assertStatus(403);

        assertDatabaseHas('journal_entries', ['id' => $journalEntry->id]);
    });
});
