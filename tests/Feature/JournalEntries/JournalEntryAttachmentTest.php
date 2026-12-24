<?php

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('journal-entries');

// Lampiran lewat `attachment_upload_id` saat jurnal dibuat atau diubah (#2075). Endpoint /attachment: DocumentAttachmentTest.
beforeEach(function () {
    Storage::fake('local');
    $this->user = createTestUserWithPermissions(['journal_entry', 'journal_entry.create', 'journal_entry.edit']);
    Sanctum::actingAs($this->user, ['*']);
    FiscalYear::factory()->create(['status' => 'open', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    [$debit, $credit] = Account::factory()->count(2)->create()->all();

    $this->payload = fn (array $overrides = [], int $creditAmount = 1000): array => [
        'entry_date' => '2026-03-15',
        'description' => 'Pembayaran sewa kantor',
        'lines' => [
            ['account_id' => $debit->id, 'debit' => 1000, 'credit' => 0],
            ['account_id' => $credit->id, 'debit' => 0, 'credit' => $creditAmount],
        ],
        ...$overrides,
    ];
    $this->token = fn (string $name) => completedChunkedUpload($this->user, 'journal_entry_attachment', $name, 'application/pdf', '%PDF-1.4');
});

test('a journal entry can be created and updated with an attachment', function () {
    $ulid = postJson('/api/journal-entries', ($this->payload)(['attachment_upload_id' => ($this->token)('memo.pdf')->id]))
        ->assertCreated()
        ->assertJsonPath('data.has_attachment', true)
        ->assertJsonPath('data.attachment_original_name', 'memo.pdf')
        ->assertJsonCount(2, 'data.lines')
        ->json('data.ulid');
    $journal = JournalEntry::query()->where('ulid', $ulid)->sole();
    $firstPath = $journal->attachment_path;

    // Tanpa token, lampiran lama tetap ada.
    putJson("/api/journal-entries/{$ulid}", ($this->payload)(['description' => 'Sewa Maret']))
        ->assertOk()
        ->assertJsonPath('data.attachment_original_name', 'memo.pdf');

    putJson("/api/journal-entries/{$ulid}", ($this->payload)(['attachment_upload_id' => ($this->token)('kuitansi.pdf')->id]))
        ->assertOk()
        ->assertJsonPath('data.attachment_original_name', 'kuitansi.pdf');

    Storage::disk('local')->assertMissing($firstPath)->assertExists($journal->fresh()->attachment_path);
});

test('a rejected journal entry does not use up the token', function () {
    $upload = ($this->token)('memo.pdf');

    postJson('/api/journal-entries', ($this->payload)(['attachment_upload_id' => $upload->id], creditAmount: 900))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('lines');
    postJson('/api/journal-entries', ($this->payload)(['attachment_upload_id' => $upload->id, 'entry_date' => '2030-01-01']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entry_date');

    expect($upload->fresh()->used_at)->toBeNull();
    Storage::disk('local')->assertExists($upload->stored_path);

    postJson('/api/journal-entries', ($this->payload)(['attachment_upload_id' => completedChunkedUpload($this->user, 'leave_attachment')->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('attachment_upload_id');
});

test('a direct attachment path in the payload is ignored', function () {
    postJson('/api/journal-entries', ($this->payload)(['attachment_path' => '../.env', 'attachment_original_name' => 'env.pdf']))
        ->assertCreated()
        ->assertJsonPath('data.has_attachment', false)
        ->assertJsonPath('data.attachment_original_name', null);
});
