<?php

use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('uploads');

// Lampiran jurnal dan faktur pelanggan (#2075). Kedua modul memakai endpoint yang sama, jadi semua tes jalan untuk keduanya.
dataset('attachment documents', [
    'journal entry' => ['journal-entries', 'journal_entry', 'accounting/journal-entries/'],
    'customer invoice' => ['customer-invoices', 'customer_invoice', 'receivables/customer-invoices/'],
]);

beforeEach(function () {
    Storage::fake('local');
});

/** Dokumen yang sudah diposting atau dikirim, lengkap dengan barisnya. */
function attachableDocument(string $resource, ?Branch $branch = null): JournalEntry|CustomerInvoice
{
    $branch ??= Branch::factory()->create();

    if ($resource === 'customer-invoices') {
        $invoice = CustomerInvoice::factory()->sent()->create([
            'branch_id' => $branch->id,
            'grand_total' => '1110000.55',
            'amount_due' => '1110000.55',
        ]);
        CustomerInvoiceItem::factory()->create(['customer_invoice_id' => $invoice->id]);

        return $invoice->fresh();
    }

    $journal = JournalEntry::factory()->create([
        'branch_id' => $branch->id,
        'status' => 'posted',
        'posted_at' => now()->subMonth(),
    ]);
    JournalEntryLine::factory()->create(['journal_entry_id' => $journal->id, 'debit' => '1110000.55']);
    JournalEntryLine::factory()->create(['journal_entry_id' => $journal->id, 'credit' => '1110000.55']);

    return $journal->fresh();
}

function attachmentToken(User $user, string $permission, string $name = 'bukti-transfer.pdf', string $bytes = '%PDF-1.4 bukti'): ChunkedUpload
{
    return completedChunkedUpload($user, "{$permission}_attachment", $name, 'application/pdf', $bytes);
}

function attachmentEditor(string $permission): User
{
    $user = createTestUserWithPermissions([$permission, "{$permission}.edit"]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Kolom dokumen dan barisnya, kecuali yang memang boleh berubah oleh lampiran.
 *
 * @return array<string, mixed>
 */
function financialSnapshot(Model $document): array
{
    $lines = $document instanceof JournalEntry ? $document->lines() : $document->items();

    return [
        'header' => collect($document->fresh()->getAttributes())
            ->except(['attachment_path', 'attachment_original_name', 'updated_at'])
            ->all(),
        'lines' => $lines->orderBy('id')->get()->map->getAttributes()->all(),
    ];
}

test('a posted document accepts an attachment without changing its figures', function (string $resource, string $permission, string $folder) {
    $user = attachmentEditor($permission);
    $document = attachableDocument($resource);
    $before = financialSnapshot($document);
    $upload = attachmentToken($user, $permission);

    postJson("/api/{$resource}/{$document->ulid}/attachment", ['upload_id' => $upload->id])
        ->assertOk()
        ->assertExactJson(['data' => [
            'ulid' => $document->ulid,
            'has_attachment' => true,
            'attachment_original_name' => 'bukti-transfer.pdf',
        ]]);

    $path = $document->fresh()->attachment_path;

    expect($path)->toStartWith($folder)->toEndWith('.pdf')
        ->and(financialSnapshot($document))->toBe($before)
        ->and($upload->fresh()->used_at)->not->toBeNull();
    Storage::disk('local')->assertExists($path)->assertMissing($upload->stored_path);

    $detail = getJson("/api/{$resource}/{$document->ulid}")
        ->assertOk()
        ->assertJsonPath('data.has_attachment', true)
        ->assertJsonPath('data.attachment_original_name', 'bukti-transfer.pdf');
    expect($detail->getContent())->not->toContain(basename($path))->not->toContain('attachment_path');
})->with('attachment documents');

test('replacing and removing delete the old file and log only the file name', function (string $resource, string $permission) {
    $user = attachmentEditor($permission);
    $document = attachableDocument($resource);
    $before = financialSnapshot($document);
    $url = "/api/{$resource}/{$document->ulid}/attachment";

    postJson($url, ['upload_id' => attachmentToken($user, $permission)->id])->assertOk();
    $firstPath = $document->fresh()->attachment_path;

    postJson($url, ['upload_id' => attachmentToken($user, $permission, 'faktur-pajak.pdf')->id])
        ->assertOk()
        ->assertJsonPath('data.attachment_original_name', 'faktur-pajak.pdf');
    $secondPath = $document->fresh()->attachment_path;

    expect($secondPath)->not->toBe($firstPath);
    Storage::disk('local')->assertMissing($firstPath)->assertExists($secondPath);

    deleteJson($url)
        ->assertOk()
        ->assertJsonPath('data.has_attachment', false)
        ->assertJsonPath('data.attachment_original_name', null);
    Storage::disk('local')->assertMissing($secondPath);

    expect($document->fresh()->only(['attachment_path', 'attachment_original_name']))
        ->toBe(['attachment_path' => null, 'attachment_original_name' => null])
        ->and(financialSnapshot($document))->toBe($before);

    $logs = Activity::query()->whereMorphedTo('subject', $document)->where('event', 'like', 'attachment_%')->orderBy('id')->get();

    expect($logs->map(fn (Activity $log): array => [
        $log->event,
        $log->causer_id,
        $log->attribute_changes['old']['attachment_original_name'],
        $log->attribute_changes['attributes']['attachment_original_name'],
    ])->all())->toBe([
        ['attachment_added', $user->id, null, 'bukti-transfer.pdf'],
        ['attachment_replaced', $user->id, 'bukti-transfer.pdf', 'faktur-pajak.pdf'],
        ['attachment_removed', $user->id, 'faktur-pajak.pdf', null],
    ]);

    $everyLog = Activity::query()->get()->toJson(JSON_UNESCAPED_SLASHES);
    expect($everyLog)->not->toContain(basename($firstPath))->not->toContain(basename($secondPath))->not->toContain('attachment_path');

    deleteJson($url)->assertNotFound()->assertJsonPath('error_code', 'document_attachment.not_found');
    getJson($url)->assertNotFound()->assertJsonPath('error_code', 'document_attachment.not_found');
})->with('attachment documents');

test('download is a private attachment with a safe file name', function (string $resource, string $permission) {
    $user = attachmentEditor($permission);
    $document = attachableDocument($resource);
    $upload = attachmentToken($user, $permission, "bukti\"\r\nX-Evil: 1\\½ ñ.pdf");

    postJson("/api/{$resource}/{$document->ulid}/attachment", ['upload_id' => $upload->id])
        ->assertOk()
        ->assertJsonPath('data.attachment_original_name', 'bukti_X-Evil: 1_½ ñ.pdf');

    $response = get("/api/{$resource}/{$document->ulid}/attachment")
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeaderMissing('X-Evil');

    expect($response->streamedContent())->toBe('%PDF-1.4 bukti')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))
        ->toStartWith('attachment; filename="bukti_X-Evil: 1_')
        ->toContain("filename*=utf-8''" . rawurlencode('bukti_X-Evil: 1_½ ñ.pdf'))
        ->not->toMatch('/[\r\n\\\\\/]/');
})->with('attachment documents');

test('another company is refused with 403 and another branch is hidden with 404', function (string $resource, string $permission) {
    $ownBranch = Branch::factory()->create();
    $user = CreatesBranchScopedUser::make($ownBranch->id, [$permission, "{$permission}.edit"]);
    Sanctum::actingAs($user, ['*']);

    $foreignCompany = attachableDocument($resource, Branch::factory()->create(['company_id' => Company::factory()->create()->id]));
    $foreignBranch = attachableDocument($resource, Branch::factory()->create(['company_id' => $ownBranch->company_id]));

    foreach ([[$foreignCompany, 403], [$foreignBranch, 404]] as [$document, $status]) {
        Storage::disk('local')->put('rahasia.pdf', '%PDF-1.4 rahasia');
        $document->forceFill(['attachment_path' => 'rahasia.pdf', 'attachment_original_name' => 'rahasia.pdf'])->saveQuietly();
        $upload = attachmentToken($user, $permission);
        $url = "/api/{$resource}/{$document->ulid}/attachment";

        getJson($url)->assertStatus($status);
        postJson($url, ['upload_id' => $upload->id])->assertStatus($status);
        // Token salah tidak boleh menghasilkan 422, yang akan membocorkan bahwa dokumennya ada.
        postJson($url, ['upload_id' => 'salah'])->assertStatus($status);
        deleteJson($url)->assertStatus($status);

        expect($document->fresh()->attachment_path)->toBe('rahasia.pdf')
            ->and($upload->fresh()->used_at)->toBeNull();
        Storage::disk('local')->assertExists('rahasia.pdf');
    }

    $own = attachableDocument($resource, $ownBranch);
    postJson("/api/{$resource}/{$own->ulid}/attachment", ['upload_id' => attachmentToken($user, $permission)->id])->assertOk();
})->with('attachment documents');

test('guests get 401, viewers can only download, and other users get 403', function (string $resource, string $permission) {
    $document = attachableDocument($resource);
    $url = "/api/{$resource}/{$document->ulid}/attachment";

    getJson($url)->assertUnauthorized();
    postJson($url, ['upload_id' => 'x'])->assertUnauthorized();
    deleteJson($url)->assertUnauthorized();

    $editor = attachmentEditor($permission);
    postJson($url, ['upload_id' => attachmentToken($editor, $permission)->id])->assertOk();

    $viewer = createTestUserWithPermissions([$permission]);
    Sanctum::actingAs($viewer, ['*']);
    getJson($url)->assertOk();
    postJson($url, ['upload_id' => attachmentToken($viewer, $permission)->id])->assertForbidden();
    deleteJson($url)->assertForbidden();

    Sanctum::actingAs(createTestUserWithPermissions(['dashboard']), ['*']);
    getJson($url)->assertForbidden();

    expect($document->fresh()->attachment_original_name)->toBe('bukti-transfer.pdf');
})->with('attachment documents');

test('only an unused token of this user and purpose is accepted, never a direct file', function (string $resource, string $permission) {
    $user = attachmentEditor($permission);
    $document = attachableDocument($resource);
    $url = "/api/{$resource}/{$document->ulid}/attachment";
    $used = attachmentToken($user, $permission);
    postJson($url, ['upload_id' => $used->id])->assertOk();
    $path = $document->fresh()->attachment_path;

    $rejected = [
        'used' => ['upload_id' => $used->id],
        'other user' => ['upload_id' => attachmentToken(User::factory()->create(), $permission)->id],
        'other purpose' => ['upload_id' => completedChunkedUpload($user, 'leave_attachment')->id],
        'array' => ['upload_id' => ['x']],
        'multipart' => ['file' => UploadedFile::fake()->create('bukti.pdf', 10, 'application/pdf')],
        'missing' => [],
    ];

    foreach ($rejected as $case => $payload) {
        expect(postJson($url, $payload)->assertUnprocessable()->json('errors'))->toHaveKey('upload_id', message: $case);
    }

    expect($document->fresh()->attachment_path)->toBe($path);
    Storage::disk('local')->assertExists($path);
})->with('attachment documents');

test('a failed replacement keeps the old file and gives the token back', function (string $resource, string $permission) {
    $user = attachmentEditor($permission);
    $document = attachableDocument($resource);
    $url = "/api/{$resource}/{$document->ulid}/attachment";
    postJson($url, ['upload_id' => attachmentToken($user, $permission)->id])->assertOk();
    $path = $document->fresh()->attachment_path;

    $upload = attachmentToken($user, $permission, 'faktur-pajak.pdf');
    Activity::creating(static fn () => throw new RuntimeException('Log audit gagal.'));

    postJson($url, ['upload_id' => $upload->id])->assertServerError();

    expect($document->fresh()->attachment_path)->toBe($path)
        ->and($upload->fresh()->used_at)->toBeNull();
    Storage::disk('local')->assertExists($path)->assertExists($upload->stored_path);
})->with('attachment documents');

test('attachment urls resolve by ulid only', function (string $resource, string $permission) {
    config(['ulid.numeric_route_fallback' => false]);
    attachmentEditor($permission);
    $document = attachableDocument($resource);

    foreach ([$document->id, (string) Str::ulid()] as $key) {
        getJson("/api/{$resource}/{$key}/attachment")->assertNotFound()->assertJsonMissingPath('error_code');
    }
})->with('attachment documents');

test('deleting a draft also deletes its attachment', function (string $resource, string $permission) {
    $user = createTestUserWithPermissions([$permission, "{$permission}.edit", "{$permission}.delete"]);
    Sanctum::actingAs($user, ['*']);
    $document = attachableDocument($resource);
    $document->forceFill(['status' => 'draft'])->saveQuietly();

    postJson("/api/{$resource}/{$document->ulid}/attachment", ['upload_id' => attachmentToken($user, $permission)->id])->assertOk();
    $path = $document->fresh()->attachment_path;

    deleteJson("/api/{$resource}/{$document->ulid}")->assertNoContent();

    expect($document->fresh())->toBeNull();
    Storage::disk('local')->assertMissing($path);
})->with('attachment documents');

test('both purposes are private and limited to pdf and images up to 10 MB', function (string $resource, string $permission) {
    expect(config("uploads.purposes.{$permission}_attachment"))->toMatchArray([
        'disk' => 'export_private',
        'extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'webp'],
        'max_kb' => 10240,
    ]);

    attachmentEditor($permission);
    $init = fn (string $name, int $size) => postJson('/api/uploads', [
        'purpose' => "{$permission}_attachment", 'file_name' => $name, 'file_size' => $size,
    ]);

    $init('memo.webp', 10 * 1024 * 1024)->assertCreated();
    $init('memo.svg', 100)->assertUnprocessable()->assertJsonValidationErrors('file_name');
    $init('memo.pdf', 10 * 1024 * 1024 + 1)->assertUnprocessable()->assertJsonValidationErrors('file_size');
})->with('attachment documents');
