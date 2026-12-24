<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('multi-entity');

const COMPANY_PDF_FIELDS = [
    'address' => "Jalan Merpati 9\nSemarang",
    'phone' => '+62 24 555 020',
    'email' => 'anak@example.com',
    'website' => 'https://www.example.com/kontak',
    'pdf_signer_name' => 'Rina Wijaya',
    'pdf_signer_title' => 'Direktur Keuangan',
];

beforeEach(function () {
    Storage::fake('local');
    $this->admin = createTestUserWithPermissions(['company', 'company.create', 'company.edit', 'company.delete', 'view_all_companies']);
    Sanctum::actingAs($this->admin);
    $this->signature = fn (string $name = 'ttd.png', string $mime = 'image/png', string $bytes = 'png-bytes', ?User $owner = null) => completedChunkedUpload($owner ?? $this->admin, 'company_signature', $name, $mime, $bytes);
});

it('menyimpan, mempertahankan, dan mengosongkan kontak serta penanda tangan', function () {
    $response = postJson('/api/companies', ['code' => 'PDF-01', 'name' => 'PT Anak Usaha Contoh', ...COMPANY_PDF_FIELDS])
        ->assertCreated()
        ->assertJsonPath('data.has_pdf_signature', false);
    $ulid = $response->json('data.ulid');
    expect($response->json('data'))->toMatchArray(COMPANY_PDF_FIELDS);

    // PUT parsial tidak menyentuh isian lain.
    putJson("/api/companies/{$ulid}", ['name' => 'PT Anak Usaha Baru'])->assertOk();
    expect(getJson("/api/companies/{$ulid}")->assertOk()->json('data'))->toMatchArray(COMPANY_PDF_FIELDS);

    $empty = array_fill_keys(array_keys(COMPANY_PDF_FIELDS), null);
    expect(putJson("/api/companies/{$ulid}", $empty)->assertOk()->json('data'))->toMatchArray($empty);
});

it('menolak isian yang tidak valid', function (string $field, mixed $value) {
    postJson('/api/companies', ['code' => 'PDF-02', 'name' => 'PT Contoh', $field => $value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    ['address', str_repeat('a', 1001)],
    ['address', ['x']],
    ['phone', str_repeat('1', 51)],
    ['email', 'bukan-email'],
    ['website', 'javascript:alert(1)'],
    ['website', 'situs kami'],
    ['website', 'ftp://example.com'],
    ['pdf_signer_name', str_repeat('a', 256)],
    ['pdf_signer_title', ['x']],
    ['clear_pdf_signature', 'mungkin'],
    ['clear_pdf_signature', null],
]);

it('mempromosikan tanda tangan ke folder permanen tanpa membocorkan path-nya', function () {
    $upload = ($this->signature)();

    $response = postJson('/api/companies', ['code' => 'PDF-03', 'name' => 'PT Contoh', 'pdf_signature_upload_id' => $upload->id])
        ->assertCreated()
        ->assertJsonPath('data.has_pdf_signature', true);
    $path = Company::query()->where('code', 'PDF-03')->value('pdf_signature_path');

    expect($path)->toStartWith('companies/signatures/')->toEndWith('.png')
        ->and($response->getContent())->not->toContain('companies\/signatures')
        ->and($upload->fresh()->used_at)->not->toBeNull();
    Storage::disk('local')->assertExists($path);

    postJson('/api/companies', ['code' => 'PDF-04', 'name' => 'PT Contoh', 'pdf_signature_upload_id' => $upload->id])
        ->assertUnprocessable()->assertJsonValidationErrors('pdf_signature_upload_id');
});

it('mengganti dan menghapus tanda tangan beserta berkas lamanya, logo tetap utuh', function () {
    $company = Company::factory()->create(['logo_path' => 'companies/logos/logo.png', 'pdf_signature_path' => 'companies/signatures/lama.png']);
    Storage::disk('local')->put('companies/logos/logo.png', 'logo');
    Storage::disk('local')->put('companies/signatures/lama.png', 'lama');

    // Berkas baru menang bila permintaan hapus ikut terkirim.
    putJson("/api/companies/{$company->ulid}", ['pdf_signature_upload_id' => ($this->signature)()->id, 'clear_pdf_signature' => true])
        ->assertOk()->assertJsonPath('data.has_pdf_signature', true);
    $path = $company->fresh()->pdf_signature_path;
    Storage::disk('local')->assertMissing('companies/signatures/lama.png');
    Storage::disk('local')->assertExists($path);

    putJson("/api/companies/{$company->ulid}", ['clear_pdf_signature' => false])
        ->assertOk()->assertJsonPath('data.has_pdf_signature', true);
    Storage::disk('local')->assertExists($path);

    putJson("/api/companies/{$company->ulid}", ['clear_pdf_signature' => true])
        ->assertOk()->assertJsonPath('data.has_pdf_signature', false);
    expect($company->fresh()->pdf_signature_path)->toBeNull();
    Storage::disk('local')->assertMissing($path);
    Storage::disk('local')->assertExists('companies/logos/logo.png');
});

it('menghapus berkas tanda tangan saat perusahaan dihapus', function () {
    $company = Company::factory()->create(['pdf_signature_path' => 'companies/signatures/ttd.png']);
    Storage::disk('local')->put('companies/signatures/ttd.png', 'png-bytes');

    deleteJson("/api/companies/{$company->ulid}")->assertNoContent();

    Storage::disk('local')->assertMissing('companies/signatures/ttd.png');
});

it('menolak token yang tidak sah dan svg yang tidak aman', function (Closure $token) {
    $company = Company::factory()->create();

    putJson("/api/companies/{$company->ulid}", ['pdf_signature_upload_id' => $token->call($this)])
        ->assertUnprocessable()->assertJsonValidationErrors('pdf_signature_upload_id');

    expect($company->fresh()->pdf_signature_path)->toBeNull();
})->with([
    'purpose logo' => [fn () => completedChunkedUpload($this->admin, 'company_entity_logo', 'logo.png', 'image/png')->id],
    'milik pengguna lain' => [fn () => ($this->signature)(owner: User::factory()->create())->id],
    'bukan token' => [fn () => ['x']],
    'svg dengan skrip' => [fn () => ($this->signature)('ttd.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')->id],
]);

it('membatalkan seluruh perubahan bila tanda tangan gagal disimpan, termasuk logo yang sudah dipromosikan', function () {
    $company = Company::factory()->create(['name' => 'PT Nama Lama']);
    $logo = completedChunkedUpload($this->admin, 'company_entity_logo', 'logo.png', 'image/png');
    $signature = ($this->signature)();
    // Berkas temp hilang setelah validasi: promosi tanda tangan gagal ketika logo sudah dipindahkan.
    Storage::disk('local')->delete((string) $signature->stored_path);

    putJson("/api/companies/{$company->ulid}", [
        'name' => 'PT Nama Baru',
        'logo_upload_id' => $logo->id,
        'pdf_signature_upload_id' => $signature->id,
    ])->assertUnprocessable()->assertJsonPath('error_code', 'company.signature_upload_failed');

    expect($company->fresh()->only(['name', 'logo_path', 'pdf_signature_path']))
        ->toBe(['name' => 'PT Nama Lama', 'logo_path' => null, 'pdf_signature_path' => null])
        ->and($logo->fresh()->used_at)->toBeNull();
});

it('tanpa view_all_companies hanya mengubah tanda tangan perusahaan sendiri', function () {
    $own = Company::factory()->create(['is_default' => true]);
    $other = Company::factory()->create(['pdf_signer_name' => 'Budi Santoso']);
    $user = CreatesBranchScopedUser::make(Branch::factory()->create(['company_id' => $own->id])->id, ['company', 'company.edit']);
    Sanctum::actingAs($user);

    putJson("/api/companies/{$own->ulid}", ['pdf_signer_name' => 'Rina Wijaya', 'pdf_signature_upload_id' => ($this->signature)(owner: $user)->id])
        ->assertOk()->assertJsonPath('data.has_pdf_signature', true);

    putJson("/api/companies/{$other->ulid}", ['pdf_signer_name' => 'Rina Wijaya', 'clear_pdf_signature' => true])->assertForbidden();
    expect($other->fresh()->pdf_signer_name)->toBe('Budi Santoso');
});

it('mendaftarkan purpose company_signature di disk branding dengan batas yang sama dengan logo entitas', function () {
    $signature = config('uploads.purposes.company_signature');
    $logo = config('uploads.purposes.company_entity_logo');

    expect($signature['folder'])->toBe('companies/signatures')
        ->and(array_diff_key($signature, ['folder' => 1]))->toBe(array_diff_key($logo, ['folder' => 1]))
        ->and(PromoteChunkedUploadAction::diskFor('company_signature'))->toBe(PromoteChunkedUploadAction::diskFor('company_entity_logo'));
});
