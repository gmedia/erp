<?php

use App\Models\ChunkedUpload;
use App\Models\MobileAppRelease;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('mobile-app');

/**
 * Membangun isi APK minimal di temp. Entri dapat dikurangi lewat $omit agar
 * setiap kasus negatif menguji satu syarat struktur saja.
 *
 * @param  list<string>  $omit  entri yang tidak disertakan: AndroidManifest.xml, classes.dex, signature
 */
function mobileAppTestApkContent(array $omit = []): string
{
    $path = tempnam(sys_get_temp_dir(), 'apk');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    if (! in_array('AndroidManifest.xml', $omit, true)) {
        $zip->addFromString('AndroidManifest.xml', '<manifest package="com.example.app" />');
    }

    if (! in_array('classes.dex', $omit, true)) {
        $zip->addFromString('classes.dex', "dex\n035\0");
    }

    if (! in_array('signature', $omit, true)) {
        $zip->addFromString('META-INF/CERT.RSA', 'test-signature');
    }

    $zip->close();

    $content = (string) file_get_contents($path);
    @unlink($path);

    return $content;
}

/**
 * APK minimal yang panjangnya kelipatan 1024 byte. Komentar ZIP (di luar entri dan
 * di luar pemeriksaan struktur) dipakai sebagai pengisi; diulang sampai pas.
 */
function mobileAppTestApkContentPaddedToKb(int $kb): string
{
    $content = mobileAppTestApkContent();
    $target = $kb * 1024;

    // Panjang komentar ZIP dicari sampai total berkas tepat $target byte; libzip
    // memperbarui EOCD setiap kali komentar diubah, jadi ukuran akhir diukur ulang.
    $comment = max(0, $target - strlen($content) - 22);

    for ($attempt = 0; $attempt < 8; $attempt++) {
        $path = tempnam(sys_get_temp_dir(), 'apk-pad');
        file_put_contents($path, $content);

        $zip = new ZipArchive;
        $zip->open($path);
        $zip->setArchiveComment(str_repeat('x', $comment));
        $zip->close();

        $padded = (string) file_get_contents($path);
        @unlink($path);

        if (strlen($padded) === $target) {
            return $padded;
        }

        $comment += $target - strlen($padded);
    }

    throw new RuntimeException('Unable to pad the test APK to the requested size.');
}

/**
 * Token chunk upload APK milik pengguna, berkas tersedia di temp (#836).
 * Dibuat per pemanggilan agar setiap test mandiri.
 */
function mobileAppTestUpload(User $owner, string $bytes, string $originalName = 'app-release.apk', string $purpose = 'mobile_app_release_apk'): ChunkedUpload
{
    return completedChunkedUpload($owner, $purpose, $originalName, 'application/vnd.android.package-archive', $bytes);
}

/**
 * Payload rilis dengan token APK. Metadata default valid; $overrides menimpa satu field.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mobileAppTestPayload(string $uploadId, array $overrides = []): array
{
    return array_merge([
        'apk_upload_id' => $uploadId,
        'version_name' => '1.0.0',
        'version_code' => 1,
        'min_supported_version_code' => 1,
    ], $overrides);
}

function mobileAppTestRelease(int $versionCode, bool $active = false, string $versionName = '1.0.0'): MobileAppRelease
{
    return MobileAppRelease::create([
        'version_name' => $versionName,
        'version_code' => $versionCode,
        'min_supported_version_code' => 1,
        'notes' => 'Release notes',
        'file_path' => 'mobile-app-releases/' . $versionCode . '.apk',
        'file_size' => 1024,
        'sha256' => str_repeat('a', 64),
        'is_active' => $active,
    ]);
}

beforeEach(function () {
    Storage::fake('local');
    config()->set('uploads.disk', 'local');

    Setting::updateOrCreate(['key' => 'company_name'], [
        'group' => 'general',
        'value' => 'PT Contoh Nusantara',
        'type' => 'string',
    ]);

    $this->admin = createTestUserWithPermissions(['mobile_app_release']);
});

it('uploads a valid apk and stores metadata', function () {
    $content = mobileAppTestApkContent();
    $upload = mobileAppTestUpload($this->admin, $content);

    Sanctum::actingAs($this->admin, ['*']);

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id, [
        'notes' => 'Rilis perdana',
    ]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.version_name', '1.0.0')
        ->assertJsonPath('data.version_code', 1)
        ->assertJsonPath('data.is_active', false);

    $release = MobileAppRelease::query()->firstOrFail();

    expect($release->sha256)->toBe(hash('sha256', $content))
        ->and($release->file_size)->toBe(strlen($content))
        ->and($release->file_path)->toStartWith('mobile-app-releases/');

    Storage::disk('local')->assertExists($release->file_path);
    expect($upload->fresh()->status)->toBe(ChunkedUpload::STATUS_USED);
});

/**
 * Membangun APK v2/v3 minimal: ZIP berisi manifest dan dex, lalu blok
 * "APK Sig Block 42" disisipkan tepat sebelum central directory. Offset
 * central directory di EOCD diperbarui agar sesuai dengan layout APK sungguhan.
 */
function mobileAppTestApkV2Content(): string
{
    $path = tempnam(sys_get_temp_dir(), 'apk-v2');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('AndroidManifest.xml', '<manifest package="com.example.app" />');
    $zip->addFromString('classes.dex', "dex\n035\0");
    $zip->close();

    $bytes = (string) file_get_contents($path);
    @unlink($path);

    $eocd = strrpos($bytes, "PK\x05\x06");
    $cdOffset = unpack('V', substr($bytes, $eocd + 16, 4))[1];
    $magic = 'APK Sig Block 42';
    $pairs = pack('V', 0) . 'FAKE-SIGNATURE-V2';
    $sizeOfBlock = strlen($pairs) + 8 + strlen($magic);
    $signingBlock = pack('P', $sizeOfBlock) . $pairs . pack('P', $sizeOfBlock) . $magic;

    $patched = substr($bytes, 0, $cdOffset) . $signingBlock . substr($bytes, $cdOffset);
    $newCdOffset = $cdOffset + strlen($signingBlock);
    $eocdNew = strrpos($patched, "PK\x05\x06");

    return substr_replace($patched, pack('V', $newCdOffset), $eocdNew + 16, 4);
}

it('accepts an apk signed with the v2 APK Signing Block', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkV2Content());

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertCreated();
});

it('rejects an apk without classes.dex and keeps no permanent file', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent(['classes.dex']));
    $before = MobileAppRelease::query()->count();

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');

    expect(MobileAppRelease::query()->count())->toBe($before);
    expect(Storage::disk('local')->allFiles('mobile-app-releases'))->toBe([]);
    expect($upload->fresh()->used_at)->toBeNull();
});

it('rejects an apk without any signature', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent(['signature']));

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');

    expect(Storage::disk('local')->allFiles('mobile-app-releases'))->toBe([]);
});

it('rejects an apk without an AndroidManifest.xml', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent(['AndroidManifest.xml']));

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');

    expect(Storage::disk('local')->allFiles('mobile-app-releases'))->toBe([]);
});

it('rejects an upload token whose purpose does not match the apk release', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent(), 'app-release.apk', 'vehicle_loan_selfie');

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');
});

it('rejects an upload token that belongs to another user', function () {
    $other = User::factory()->create();
    $upload = mobileAppTestUpload($other, mobileAppTestApkContent());

    Sanctum::actingAs($this->admin, ['*']);

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');
});

it('rejects an upload token whose original name is not an apk', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent(), 'app-release.txt');

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');
});

it('rejects a file whose content is not an apk package', function () {
    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, 'not an android package');

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');
});

it('rejects an apk that exceeds the purpose size limit at complete and stores no permanent file', function () {
    config()->set('uploads.chunk_size', 4);
    Sanctum::actingAs($this->admin, ['*']);

    // APK 1 KB+ (komentar ZIP sebagai pengisi) agar melebihi batas 1 KB di bawah.
    $bytes = mobileAppTestApkContentPaddedToKb(2);
    $created = postJson('/api/uploads', [
        'purpose' => 'mobile_app_release_apk',
        'file_name' => 'app-release.apk',
        'file_size' => strlen($bytes),
    ])->assertCreated()->json('data');
    $upload = $created['upload_id'];

    $chunkSize = (int) config('uploads.chunk_size');
    for ($index = 0; $index < $created['total_chunks']; $index++) {
        putJson("/api/uploads/{$upload}/chunks/{$index}", [
            'chunk' => UploadedFile::fake()->createWithContent("chunk-{$index}", substr($bytes, $index * $chunkSize, $chunkSize)),
        ])->assertOk();
    }

    // Batas 1 KB di bawah ukuran APK (2 KB): complete harus menolak sebelum promosi.
    config()->set('uploads.purposes.mobile_app_release_apk.max_kb', 1);

    postJson("/api/uploads/{$upload}/complete")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload']);

    expect(Storage::disk('local')->allFiles('mobile-app-releases'))->toBe([])
        ->and(MobileAppRelease::query()->count())->toBe(0);
});

it('accepts an apk exactly at the purpose size limit through complete and store', function () {
    config()->set('uploads.chunk_size', 4096);
    Sanctum::actingAs($this->admin, ['*']);

    // APK tepat 1 KB (1024 byte) dengan batas max_kb = 1: harus lolos.
    $bytes = mobileAppTestApkContentPaddedToKb(1);
    config()->set('uploads.purposes.mobile_app_release_apk.max_kb', 1);

    $created = postJson('/api/uploads', [
        'purpose' => 'mobile_app_release_apk',
        'file_name' => 'app-release.apk',
        'file_size' => strlen($bytes),
    ])->assertCreated()->json('data');
    $upload = $created['upload_id'];

    $chunkSize = (int) config('uploads.chunk_size');
    for ($index = 0; $index < $created['total_chunks']; $index++) {
        putJson("/api/uploads/{$upload}/chunks/{$index}", [
            'chunk' => UploadedFile::fake()->createWithContent("chunk-{$index}", substr($bytes, $index * $chunkSize, $chunkSize)),
        ])->assertOk();
    }

    postJson("/api/uploads/{$upload}/complete")->assertOk();

    post('/api/mobile-app-releases', mobileAppTestPayload($upload), ['Accept' => 'application/json'])
        ->assertCreated();

    expect(MobileAppRelease::query()->count())->toBe(1);
});

it('requires the version code to be greater than the active release', function () {
    mobileAppTestRelease(10, true);

    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent());

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id, [
        'version_code' => 10,
    ]), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('version_code');

    expect($upload->fresh()->used_at)->toBeNull();
});

it('accepts a version code greater than the active release', function () {
    mobileAppTestRelease(10, true);

    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent());

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id, [
        'version_name' => '1.1.0',
        'version_code' => 11,
    ]), ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.version_code', 11);
});

it('forbids release management without the mobile_app_release permission', function () {
    $outsider = User::factory()->create();
    Sanctum::actingAs($outsider, ['*']);

    $upload = mobileAppTestUpload($outsider, mobileAppTestApkContent());

    getJson('/api/mobile-app-releases')->assertForbidden();

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id), ['Accept' => 'application/json'])
        ->assertForbidden();
});

it('requires authentication to download the apk', function () {
    mobileAppTestRelease(1, true);

    getJson('/api/mobile-app/download')->assertUnauthorized();
});

it('downloads the active release with a company and version filename', function () {
    $release = mobileAppTestRelease(1, true, '1.0.0');
    Storage::disk('local')->put($release->file_path, mobileAppTestApkContent());

    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);

    get('/api/mobile-app/download')
        ->assertOk()
        ->assertDownload('pt-contoh-nusantara-1.0.0.apk');
});

it('exposes the latest release publicly', function () {
    mobileAppTestRelease(7, true, '1.4.0');

    getJson('/api/mobile-app/latest')
        ->assertOk()
        ->assertJsonPath('data.version_name', '1.4.0')
        ->assertJsonPath('data.version_code', 7)
        ->assertJsonPath('data.min_supported_version_code', 1)
        ->assertJsonPath('data.sha256', str_repeat('a', 64))
        ->assertJsonPath('data.download_page_url', url('/mobile-app'));
});

it('returns not found for the latest release when none is active', function () {
    getJson('/api/mobile-app/latest')->assertNotFound();
});

it('returns an empty state for the download page when no release is active', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);

    getJson('/api/mobile-app')
        ->assertOk()
        ->assertJsonPath('data', null);
});

it('activates a single release and deactivates it again', function () {
    $first = mobileAppTestRelease(1, true, '1.0.0');
    $second = mobileAppTestRelease(2, false, '1.1.0');

    Sanctum::actingAs($this->admin, ['*']);

    patchJson("/api/mobile-app-releases/{$second->ulid}/activate")
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    expect($first->fresh()->is_active)->toBeFalse()
        ->and($second->fresh()->is_active)->toBeTrue();

    patchJson("/api/mobile-app-releases/{$second->ulid}/deactivate")
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    expect($second->fresh()->is_active)->toBeFalse();
});

it('lists releases with search, active filter, and pagination', function () {
    mobileAppTestRelease(1, true, '1.0.0');
    mobileAppTestRelease(2, false, '2.0.0');

    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/mobile-app-releases?search=2.0.0&per_page=10')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.version_name', '2.0.0');

    getJson('/api/mobile-app-releases?is_active=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.version_code', 1);

    getJson('/api/mobile-app-releases?per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.total', 2);
});

it('validates the release index filters', function () {
    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/mobile-app-releases?per_page=500')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
});

it('requires the apk upload token on upload', function () {
    Sanctum::actingAs($this->admin, ['*']);

    post('/api/mobile-app-releases', [
        'version_name' => '1.0.0',
        'version_code' => 1,
        'min_supported_version_code' => 1,
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apk_upload_id');
});

it('rejects a duplicate version code', function () {
    mobileAppTestRelease(5, false, '0.9.0');

    Sanctum::actingAs($this->admin, ['*']);

    $upload = mobileAppTestUpload($this->admin, mobileAppTestApkContent());

    post('/api/mobile-app-releases', mobileAppTestPayload($upload->id, [
        'version_code' => 5,
    ]), ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('version_code');
});

it('returns not found when the active release file is missing', function () {
    mobileAppTestRelease(1, true);

    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);

    getJson('/api/mobile-app/download')->assertNotFound();
});
