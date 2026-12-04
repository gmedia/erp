<?php

use App\Models\ChunkedUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('import');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['*']);
});

test('complete rejects binary content whose MIME is outside the import_spreadsheet whitelist', function () {
    $init = postJson('/api/uploads', [
        'purpose' => 'import_spreadsheet',
        'file_name' => 'data.xlsx',
        'file_size' => 8,
    ])->assertCreated();

    $uploadId = $init->json('data.upload_id');
    $bytes = "\x89PNG\r\n\x1a\n";

    putJson("/api/uploads/{$uploadId}/chunks/0", [
        'chunk' => UploadedFile::fake()->createWithContent('chunk-0', $bytes),
    ])->assertOk();

    postJson("/api/uploads/{$uploadId}/complete")
        ->assertUnprocessable();

    expect(ChunkedUpload::query()->find($uploadId)->status)->not->toBe(ChunkedUpload::STATUS_COMPLETED);
});

test('init rejects a file larger than the import_spreadsheet limit', function () {
    $maxBytes = config('uploads.purposes.import_spreadsheet.max_kb') * 1024;

    postJson('/api/uploads', [
        'purpose' => 'import_spreadsheet',
        'file_name' => 'besar.xlsx',
        'file_size' => $maxBytes + 1,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file_size']);
});

test('init accepts a spreadsheet within the import_spreadsheet limit', function () {
    postJson('/api/uploads', [
        'purpose' => 'import_spreadsheet',
        'file_name' => 'karyawan.xlsx',
        'file_size' => 2048,
    ])
        ->assertCreated()
        ->assertJsonPath('data.purpose', 'import_spreadsheet');
});

test('import_spreadsheet keeps the 10 MB limit used before chunked upload', function () {
    expect(config('uploads.purposes.import_spreadsheet.max_kb'))->toBe(10240);
});
