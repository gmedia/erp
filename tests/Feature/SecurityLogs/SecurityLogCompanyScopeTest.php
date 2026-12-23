<?php

use App\Models\Company;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('security-logs');

/**
 * Alamat IP menjadi penanda baris pada daftar dan ekspor.
 *
 * @param  array<string, mixed>  $attributes
 */
function slcsLog(string $ip, ?User $user, array $attributes = []): SecurityLog
{
    return SecurityLog::factory()->create(['ip_address' => $ip, 'user_id' => $user?->id, ...$attributes]);
}

function slcsFailedLogin(string $ip, string $email): SecurityLog
{
    return SecurityLog::factory()->failed($email)->create(['ip_address' => $ip]);
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function slcsListed(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/security-logs?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('ip_address')->sort()->values()->all();
}

/**
 * Kolom alamat IP pada berkas ekspor.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function slcsExported(array $filters = [], array $headers = []): array
{
    $filename = postJson('/api/security-logs/export', $filters, $headers)->assertOk()->json('filename');

    return collect(Excel::toArray(null, 'exports/' . $filename, 'public')[0])
        ->skip(1)->pluck(4)->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['security_log', 'security_log.export']);
    $this->userB = createCompanyUser($this->companyB, ['security_log', 'security_log.export']);
});

test('daftar, pencarian, dan ekspor hanya memuat perusahaan aktif', function () {
    slcsLog('192.168.10.21', $this->userA);
    slcsLog('192.168.20.7', $this->userB);

    Sanctum::actingAs($this->userA);
    expect(slcsListed())->toBe(['192.168.10.21'])
        ->and(slcsListed('&sort_by=user_id'))->toBe(['192.168.10.21'])
        ->and(slcsListed('&search=192.168'))->toBe(['192.168.10.21'])
        ->and(slcsListed('&search=' . urlencode($this->userB->email)))->toBe([])
        ->and(slcsListed('&user_id=' . $this->userB->id))->toBe([])
        ->and(slcsExported())->toBe(['192.168.10.21'])
        ->and(slcsExported(['search' => '192.168']))->toBe(['192.168.10.21']);

    Sanctum::actingAs($this->userB);
    expect(slcsListed())->toBe(['192.168.20.7'])
        ->and(slcsExported())->toBe(['192.168.20.7']);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    slcsLog('192.168.10.21', $this->userA);
    slcsLog('192.168.20.7', $this->userB);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['security_log', 'security_log.export', 'view_all_companies']));
    expect(slcsListed())->toBe(['192.168.10.21'])
        ->and(slcsListed(headers: $companyB))->toBe(['192.168.20.7'])
        ->and(slcsExported(headers: $companyB))->toBe(['192.168.20.7']);

    Sanctum::actingAs($this->userA);
    getJson('/api/security-logs', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/security-logs/export', [], $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('login gagal tanpa pengguna mengikuti perusahaan pemilik e-mailnya', function () {
    slcsFailedLogin('192.168.10.1', $this->userA->email);
    slcsFailedLogin('192.168.20.1', $this->userB->email);
    // Login gagal di POS menyimpan pengguna sekaligus e-mail yang diketik: pengguna yang menentukan.
    slcsLog('192.168.20.2', $this->userB, ['event' => SecurityLog::EVENT_LOGIN_FAILED, 'attempted_email' => $this->userA->email]);

    Sanctum::actingAs($this->userA);
    expect(slcsListed())->toBe(['192.168.10.1'])
        ->and(slcsListed('&search=' . urlencode($this->userB->email)))->toBe([])
        ->and(slcsExported())->toBe(['192.168.10.1']);

    Sanctum::actingAs($this->userB);
    expect(slcsListed())->toBe(['192.168.20.1', '192.168.20.2'])
        ->and(slcsExported())->toBe(['192.168.20.1', '192.168.20.2']);
});

test('baris tanpa pengguna yang dikenal milik perusahaan default', function () {
    slcsFailedLogin('203.0.113.9', 'tidak.terdaftar@example.com');
    slcsLog('198.51.100.7', null, ['event' => SecurityLog::EVENT_PAYMENT_WEBHOOK_REJECTED]);

    Sanctum::actingAs($this->userA);
    expect(slcsListed())->toBe(['198.51.100.7', '203.0.113.9'])
        ->and(slcsExported())->toBe(['198.51.100.7', '203.0.113.9']);

    Sanctum::actingAs($this->userB);
    expect(slcsListed())->toBe([])
        ->and(slcsExported())->toBe([]);
});
