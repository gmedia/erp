<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\ChunkedUpload;
use App\Models\User;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('uploads');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    config()->set('uploads.chunk_size', 4);

    Storage::fake('local');

    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user);
});

/**
 * Berkas teks 10 byte dengan chunk 4 byte = 3 potongan (4, 4, 2).
 */
function uploadPayload(string $name = 'catatan.txt', int $size = 10): array
{
    return ['purpose' => 'test', 'file_name' => $name, 'file_size' => $size];
}

function chunkFile(int $index, string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent("chunk-{$index}", $content);
}

test('inisialisasi upload mengembalikan token dan jumlah potongan', function () {
    $response = postJson('/api/uploads', uploadPayload());

    $response->assertCreated()
        ->assertJsonPath('data.purpose', 'test')
        ->assertJsonPath('data.total_chunks', 3)
        ->assertJsonPath('data.status', 'uploading');

    expect(ChunkedUpload::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

test('purpose tidak dikenal ditolak', function () {
    postJson('/api/uploads', ['purpose' => 'tidak-ada', 'file_name' => 'a.txt', 'file_size' => 5])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['purpose']);
});

test('ukuran melebihi maksimum purpose ditolak', function () {
    $maxBytes = config('uploads.purposes.test.max_kb') * 1024;

    postJson('/api/uploads', uploadPayload('besar.txt', $maxBytes + 1))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file_size']);
});

test('potongan dapat dikirim ulang tanpa menggandakan hitungan (idempoten)', function () {
    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'abcd')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'abcd')])->assertOk();

    $this->assertDatabaseCount('chunked_upload_chunks', 1);
    $this->assertDatabaseHas('chunked_uploads', ['id' => $upload, 'received_chunks' => 1]);
});

test('resume: status mengembalikan potongan yang sudah diterima', function () {
    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'abcd')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/2", ['chunk' => chunkFile(2, 'ij')])->assertOk();

    getJson("/api/uploads/{$upload}")
        ->assertOk()
        ->assertJsonPath('data.received_chunks', 2)
        ->assertJsonPath('data.received_indexes', [0, 2]);
});

test('complete menggabungkan potongan dan memvalidasi MIME dari isi berkas', function () {
    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'Halo')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/1", ['chunk' => chunkFile(1, ' dun')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/2", ['chunk' => chunkFile(2, 'ia')])->assertOk();

    postJson("/api/uploads/{$upload}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.mime_type', 'text/plain');

    expect(Storage::disk('local')->exists("tmp/uploads/{$upload}"))->toBeTrue();
});

/**
 * Mengunggah isi berkas secara utuh per potongan lalu mengembalikan respons complete.
 */
function uploadWholeFile(string $name, string $content): TestResponse
{
    $chunkSize = (int) config('uploads.chunk_size');
    $created = postJson('/api/uploads', uploadPayload($name, strlen($content)))->json('data');
    $upload = $created['upload_id'];

    for ($index = 0; $index < $created['total_chunks']; $index++) {
        $part = substr($content, $index * $chunkSize, $chunkSize);
        putJson("/api/uploads/{$upload}/chunks/{$index}", ['chunk' => chunkFile($index, $part)])->assertOk();
    }

    return postJson("/api/uploads/{$upload}/complete");
}

test('MIME dideteksi dari isi, bukan dari nama berkas', function () {
    // Nama .txt tetapi isi PNG yang valid: finfo membaca image/png, bukan text/plain.
    $png = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0";

    uploadWholeFile('gambar.txt', $png)
        ->assertOk()
        ->assertJsonPath('data.mime_type', 'image/png');
});

test('isi berkas dengan MIME yang tidak diizinkan purpose ditolak walau namanya .txt', function () {
    // Isi biner acak bukan text/plain; nama .txt tidak mengubah keputusan.
    $binary = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f";

    uploadWholeFile('palsu.txt', $binary)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload']);
});

test('upload milik pengguna lain tidak dapat diakses (404)', function () {
    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    Sanctum::actingAs(User::factory()->create());

    getJson("/api/uploads/{$upload}")->assertNotFound();
    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'abcd')])->assertNotFound();
    postJson("/api/uploads/{$upload}/complete")->assertNotFound();
});

test('permintaan tanpa autentikasi ditolak', function () {
    $this->app['auth']->forgetGuards();

    postJson('/api/uploads', uploadPayload())->assertUnauthorized();
});

test('token sekali pakai: promote kedua untuk token yang sama ditolak', function () {
    $upload = ChunkedUpload::factory()->completed()->create([
        'user_id' => $this->user->id,
        'purpose' => 'test',
        'original_name' => 'catatan.txt',
        'total_size' => 4,
        'total_chunks' => 1,
        'received_chunks' => 1,
    ]);
    Storage::disk('local')->put('tmp/uploads/test-upload.bin', 'abcd');
    $upload->update(['stored_path' => 'tmp/uploads/test-upload.bin']);

    $action = app(PromoteChunkedUploadAction::class);
    $permanent = $action->execute($upload->id, 'test');

    expect($permanent)->toStartWith('test-uploads/')
        ->and(Storage::disk('local')->exists($permanent))->toBeTrue()
        ->and(Storage::disk('local')->exists('tmp/uploads/test-upload.bin'))->toBeFalse();

    expect(fn () => $action->execute($upload->id, 'test'))
        ->toThrow(RuntimeException::class);
});

test('token kedaluwarsa tidak dapat dipindahkan atau divalidasi', function () {
    $upload = ChunkedUpload::factory()->completed()->expired()->create([
        'user_id' => $this->user->id,
        'purpose' => 'test',
    ]);

    $rule = new UploadTokenRule('test');
    $failed = false;
    $rule->validate('upload_id', $upload->id, function () use (&$failed) {
        $failed = true;
    });

    expect($failed)->toBeTrue();
});

/**
 * Membuat upload rilis APK dengan ukuran $bytes (batas init masih normal), lalu
 * menurunkan max_kb purpose ke $maxKb sebelum complete. Penegakan batas di complete
 * (CompleteChunkedUploadAction) adalah yang diuji; init tidak menolak karena batas
 * init sudah diturunkan setelah token dibuat.
 */
function apkCompleteWithLimit(string $bytes, int $maxKb): TestResponse
{
    $created = postJson('/api/uploads', [
        'purpose' => 'mobile_app_release_apk',
        'file_name' => 'app-release.apk',
        'file_size' => strlen($bytes),
    ])->assertCreated()->json('data');
    $upload = $created['upload_id'];

    $chunkSize = (int) config('uploads.chunk_size');
    for ($index = 0; $index < $created['total_chunks']; $index++) {
        $part = substr($bytes, $index * $chunkSize, $chunkSize);
        putJson("/api/uploads/{$upload}/chunks/{$index}", ['chunk' => chunkFile($index, $part)])->assertOk();
    }

    config()->set('uploads.purposes.mobile_app_release_apk.max_kb', $maxKb);

    return postJson("/api/uploads/{$upload}/complete");
}

test('complete rilis APK melebihi max_kb ditolak 422 dan tidak meninggalkan berkas permanen', function () {
    // 1025 byte melebihi batas 1 KB (1024 byte) walau MIME-nya APK/ZIP yang diizinkan.
    $bytes = "PK\x03\x04" . str_repeat("\0", 1025 - 4);

    $response = apkCompleteWithLimit($bytes, 1);

    $response->assertUnprocessable()->assertJsonValidationErrors(['upload']);

    expect(Storage::disk('local')->allFiles('mobile-app-releases'))->toBe([]);
    expect(ChunkedUpload::query()->where('purpose', 'mobile_app_release_apk')->value('status'))
        ->not->toBe(ChunkedUpload::STATUS_COMPLETED);
});

test('complete rilis APK tepat pada max_kb berhasil', function () {
    // Tepat 1024 byte = batas 1 KB; tidak melebihi, sehingga lolos.
    $bytes = "PK\x03\x04" . str_repeat("\0", 1024 - 4);

    $response = apkCompleteWithLimit($bytes, 1);

    $response->assertOk()->assertJsonPath('data.status', 'completed');
    expect(Storage::disk('local')->exists('tmp/uploads/' . $response->json('data.upload_id')))->toBeTrue();
});

test('perintah cleanup menghapus potongan dan record kedaluwarsa, tidak menyentuh yang masih berlaku', function () {
    $expired = ChunkedUpload::factory()->expired()->create(['user_id' => $this->user->id]);
    $active = ChunkedUpload::factory()->create(['user_id' => $this->user->id]);

    Storage::disk('local')->put("chunks/{$expired->id}/0", 'abcd');
    Storage::disk('local')->put("chunks/{$active->id}/0", 'abcd');

    $this->artisan('uploads:cleanup')->assertSuccessful();

    expect(ChunkedUpload::query()->whereKey($expired->id)->exists())->toBeFalse()
        ->and(ChunkedUpload::query()->whereKey($active->id)->exists())->toBeTrue()
        ->and(Storage::disk('local')->exists("chunks/{$expired->id}/0"))->toBeFalse()
        ->and(Storage::disk('local')->exists("chunks/{$active->id}/0"))->toBeTrue();
});

test('setelah complete berkas wajib ada di disk tujuan (uploads.disk) dan token completed', function () {
    // Disk potongan dan disk tujuan dibuat berbeda agar bug lintas-disk terdeteksi.
    config()->set('uploads.chunks_disk', 'chunks-test');
    config()->set('uploads.disk', 'objects-test');
    Storage::fake('chunks-test');
    Storage::fake('objects-test');

    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'Halo')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/1", ['chunk' => chunkFile(1, ' dun')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/2", ['chunk' => chunkFile(2, 'ia')])->assertOk();

    postJson("/api/uploads/{$upload}/complete")->assertOk();

    $stored = ChunkedUpload::query()->findOrFail($upload)->stored_path;

    expect($stored)->not->toBeNull()
        ->and(Storage::disk(config('uploads.disk'))->exists($stored))->toBeTrue()
        ->and(Storage::disk(config('uploads.disk'))->get($stored))->toBe('Halo dunia');
});

test('complete gagal jelas dan TIDAK menandai completed bila disk tujuan gagal menulis', function () {
    config()->set('uploads.chunks_disk', 'chunks-test');
    config()->set('uploads.disk', 'objects-test');
    Storage::fake('chunks-test');
    Storage::fake('objects-test');

    // Disk tujuan yang menolak tulis: perilaku disk dengan throw=false (writeStream mengembalikan false, tanpa exception).
    $failingTarget = Mockery::mock(Filesystem::class);
    $failingTarget->shouldReceive('writeStream')->andReturnFalse();
    Storage::set('objects-test', $failingTarget);

    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'Halo')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/1", ['chunk' => chunkFile(1, ' dun')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/2", ['chunk' => chunkFile(2, 'ia')])->assertOk();

    postJson("/api/uploads/{$upload}/complete")
        ->assertStatus(500)
        ->assertJsonPath('message', 'Berkas gagal disimpan ke penyimpanan tujuan.');

    expect(ChunkedUpload::query()->findOrFail($upload)->status)->not->toBe('completed');
});

test('complete membedakan berkas potongan tidak ada dari gagal membaca stream', function () {
    $upload = postJson('/api/uploads', uploadPayload())->json('data.upload_id');

    putJson("/api/uploads/{$upload}/chunks/0", ['chunk' => chunkFile(0, 'Halo')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/1", ['chunk' => chunkFile(1, ' dun')])->assertOk();
    putJson("/api/uploads/{$upload}/chunks/2", ['chunk' => chunkFile(2, 'ia')])->assertOk();

    // Potongan 1 hilang dari disk potongan (bukan stream gagal).
    Storage::disk('local')->delete("chunks/{$upload}/1");

    postJson("/api/uploads/{$upload}/complete")
        ->assertStatus(422)
        ->assertJsonPath('errors.upload.0', 'Potongan ke-1 tidak ditemukan di penyimpanan.');
});
