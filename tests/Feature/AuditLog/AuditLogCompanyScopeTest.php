<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\PortalAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('audit-logs');

/**
 * @param  array<string, Model|null>  $rows  ringkasan => pelaku (null = proses sistem)
 */
function alcsSeed(array $rows): void
{
    // Factory ikut mencatat aktivitas; sisakan baris uji saja.
    Activity::query()->delete();

    foreach ($rows as $description => $causer) {
        Activity::query()->create([
            'log_name' => 'finance',
            'description' => $description,
            'event' => 'updated',
            'subject_type' => JournalEntry::class,
            'subject_id' => 42,
            'causer_type' => $causer?->getMorphClass(),
            'causer_id' => $causer?->getKey(),
        ]);
    }
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function alcsListed(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/audit-logs?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('description')->sort()->values()->all();
}

/**
 * Kolom ringkasan pada berkas ekspor.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function alcsExported(array $filters = [], array $headers = []): array
{
    $filename = postJson('/api/audit-logs/export', $filters, $headers)->assertOk()->json('filename');

    return collect(Excel::toArray(null, 'exports/' . $filename, 'public')[0])
        ->skip(1)->pluck(5)->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['audit_log', 'audit_log.export']);
    $this->userB = createCompanyUser($this->companyB, ['audit_log', 'audit_log.export']);
});

test('daftar, pencarian, dan ekspor hanya memuat perusahaan aktif', function () {
    alcsSeed(['Jurnal Jakarta' => $this->userA, 'Jurnal Surabaya' => $this->userB]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&sort_by=causer_id'))->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&search=Jurnal'))->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&search=Surabaya'))->toBe([])
        ->and(alcsListed('&causer_id=' . $this->userB->id))->toBe([])
        ->and(alcsExported())->toBe(['Jurnal Jakarta'])
        ->and(alcsExported(['search' => 'Jurnal']))->toBe(['Jurnal Jakarta']);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Jurnal Surabaya'])
        ->and(alcsExported())->toBe(['Jurnal Surabaya']);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $auditor = createCompanyUser($this->companyA, ['audit_log', 'audit_log.export', 'view_all_companies']);
    alcsSeed(['Jurnal Jakarta' => $this->userA, 'Jurnal Surabaya' => $this->userB]);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs($auditor);
    expect(alcsListed())->toBe(['Jurnal Jakarta'])
        ->and(alcsListed(headers: $companyB))->toBe(['Jurnal Surabaya'])
        ->and(alcsExported(headers: $companyB))->toBe(['Jurnal Surabaya']);

    Sanctum::actingAs($this->userA);
    getJson('/api/audit-logs', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/audit-logs/export', [], $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('baris tanpa pengguna milik perusahaan default', function () {
    alcsSeed([
        'Proses terjadwal' => null,
        'Akun sudah dihapus' => tap(User::factory()->create())->delete(),
        'Pelaku bukan akun' => $this->companyB,
        'Jurnal Surabaya' => $this->userB,
    ]);
    $withoutUser = ['Akun sudah dihapus', 'Pelaku bukan akun', 'Proses terjadwal'];

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe($withoutUser)
        ->and(alcsExported())->toBe($withoutUser);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Jurnal Surabaya'])
        ->and(alcsExported())->toBe(['Jurnal Surabaya']);
});

test('pelaku akun portal mengikuti perusahaan akunnya, bukan pengguna yang id-nya sama', function () {
    $portalAccount = PortalAccount::query()->forceCreate([
        'id' => $this->userA->id,
        'company_id' => $this->companyB->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => Customer::factory()->create(['company_id' => $this->companyB->id])->id,
        'name' => 'Toko Sinar Jaya',
        'email' => 'sinar.jaya@example.com',
        'password' => 'kata-sandi-portal-123',
        'is_active' => true,
    ]);
    alcsSeed(['Dokumen lewat portal' => $portalAccount]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe([]);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Dokumen lewat portal'])
        ->and(alcsExported())->toBe(['Dokumen lewat portal']);
});
