<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\PersonalDataIncident;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('personal-data-incidents');

const PDI_VIEW = ['personal_data_incident'];
const PDI_CREATE = [...PDI_VIEW, 'personal_data_incident.create'];
const PDI_APPROVE = [...PDI_VIEW, 'personal_data_incident.approve_close'];

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pdiPayload(array $overrides = []): array
{
    return [
        'title' => 'Akses tidak sah pada laporan kontak pelanggan',
        'severity' => 'high',
        'affected_data_categories' => ['contact', 'transaction'],
        'estimated_affected_count' => 120,
        'summary' => 'Akun staf mengekspor daftar kontak di luar cakupan tugas operasional.',
        'containment_actions' => 'Sesi akun dicabut dan kata sandi segera direset.',
        ...$overrides,
    ];
}

function pdiCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
}

/**
 * @param  list<string>  $permissions
 */
function pdiActAs(array $permissions, ?Company $company = null): User
{
    $user = createCompanyUser($company ?? pdiCompany(), $permissions);
    Sanctum::actingAs($user);

    return $user;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function pdiCreate(array $overrides = []): PersonalDataIncident
{
    $ulid = postJson('/api/personal-data-incidents', pdiPayload($overrides))
        ->assertCreated()
        ->json('data.ulid');

    return PersonalDataIncident::query()->where('ulid', $ulid)->firstOrFail();
}

beforeEach(function () {
    $this->company = pdiCompany();
});

it('registers an incident with number, ulid, reporter, and 72 clock-hour deadline', function () {
    $user = pdiActAs(PDI_CREATE);
    $this->travelTo('2026-06-12 15:30:00');

    $response = postJson('/api/personal-data-incidents', pdiPayload([
        'detected_at' => '2026-06-12T14:00:00Z',
    ]))
        ->assertCreated()
        ->assertJsonPath('data.status', 'detected')
        ->assertJsonPath('data.severity', 'high')
        ->assertJsonPath('data.close_pending', false)
        ->assertJsonPath('data.reported_by.id', $user->id)
        ->assertJsonPath('data.deadline_state', 'on_track')
        ->assertJsonPath('data.is_approaching', false)
        ->assertJsonPath('data.is_overdue', false);

    $incident = PersonalDataIncident::query()->sole();

    // 12 Juni 2026 adalah Jumat: akhir pekan ikut dihitung (72 jam kalender).
    expect($incident->incident_number)->toBe('PDI-2026-000001')
        ->and($incident->deadline_at->equalTo($incident->detected_at->copy()->addHours(72)))->toBeTrue()
        ->and($incident->detected_at->utc()->format('Y-m-d H:i'))->toBe('2026-06-12 14:00')
        ->and($response->json('data.ulid'))->toBe($incident->ulid);
});

it('uses personal_data_deadline_hours setting for new incidents only', function () {
    pdiActAs([...PDI_CREATE, 'admin_setting', 'admin_setting.edit']);
    $first = postJson('/api/personal-data-incidents', pdiPayload())->json('data.deadline_at');

    putJson('/api/admin-settings', ['personal_data_deadline_hours' => 48])->assertOk();
    expect(Setting::get('personal_data_deadline_hours'))->toBe(48);

    postJson('/api/personal-data-incidents', pdiPayload())->assertCreated();

    $hours = PersonalDataIncident::query()->orderBy('id')->get()
        ->map(fn (PersonalDataIncident $incident): int => (int) round($incident->detected_at->diffInHours($incident->deadline_at)));

    expect($hours->all())->toBe([72, 48])
        ->and(PersonalDataIncident::query()->orderBy('id')->firstOrFail()->deadline_at->toIso8601String())->toBe($first);
});

it('validates required metadata and structured categories on create', function () {
    pdiActAs(PDI_CREATE);

    postJson('/api/personal-data-incidents', [])
        ->assertJsonValidationErrors(['title', 'severity', 'affected_data_categories', 'summary']);

    postJson('/api/personal-data-incidents', pdiPayload([
        'affected_data_categories' => ['invalid_category'],
        'detected_at' => now()->addDay()->toIso8601String(),
        'estimated_affected_count' => -5,
    ]))->assertJsonValidationErrors([
        'affected_data_categories.0',
        'detected_at',
        'estimated_affected_count',
    ]);
});

it('computes and filters on_track, approaching, and overdue 72-hour states', function () {
    $creator = pdiActAs(PDI_CREATE);
    $incident = pdiCreate();

    $detail = fn () => getJson("/api/personal-data-incidents/{$incident->ulid}")->assertOk()->json('data');
    $count = fn (string $deadline) => getJson("/api/personal-data-incidents?deadline={$deadline}")->assertOk()->json('meta.total');

    expect($detail()['deadline_state'])->toBe('on_track')
        ->and($detail()['is_approaching'])->toBeFalse()
        ->and($detail()['is_overdue'])->toBeFalse()
        ->and($count('on_track'))->toBe(1)
        ->and($count('approaching'))->toBe(0)
        ->and($count('overdue'))->toBe(0);

    $this->travel(48)->hours();
    expect($detail()['deadline_state'])->toBe('approaching')
        ->and($detail()['is_approaching'])->toBeTrue()
        ->and($detail()['is_overdue'])->toBeFalse()
        ->and($count('on_track'))->toBe(0)
        ->and($count('approaching'))->toBe(1)
        ->and($count('overdue'))->toBe(0);

    $this->travel(25)->hours();
    expect($detail()['deadline_state'])->toBe('overdue')
        ->and($detail()['is_approaching'])->toBeFalse()
        ->and($detail()['is_overdue'])->toBeTrue()
        ->and($count('overdue'))->toBe(1)
        ->and($count('approaching'))->toBe(0);

    postJson("/api/personal-data-incidents/{$incident->ulid}/assess")->assertOk();
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'authority_notified_at' => now()->subMinute()->toIso8601String(),
    ])->assertOk();
    postJson("/api/personal-data-incidents/{$incident->ulid}/request-close", [
        'closure_notes' => 'Evaluasi selesai dan kontrol akses diperkuat.',
    ])->assertOk();

    pdiActAs(PDI_APPROVE);
    postJson("/api/personal-data-incidents/{$incident->ulid}/approve-close")
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.deadline_state', null)
        ->assertJsonPath('data.is_approaching', false)
        ->assertJsonPath('data.is_overdue', false)
        ->assertJsonPath('data.closed_by.id', $creator->id);

    expect($count('overdue'))->toBe(0);
});

it('enforces strict lifecycle transitions and two-person close approval', function () {
    $initiator = pdiActAs([...PDI_CREATE, ...PDI_APPROVE]);
    $incident = pdiCreate();

    // Tidak boleh melompati tahap detected.
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'authority_notified_at' => now()->toIso8601String(),
    ])->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');
    postJson("/api/personal-data-incidents/{$incident->ulid}/request-close", [
        'closure_notes' => 'Terlalu cepat.',
    ])->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');
    postJson("/api/personal-data-incidents/{$incident->ulid}/approve-close")
        ->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');

    // Update hanya mengubah metadata terbuka.
    putJson("/api/personal-data-incidents/{$incident->ulid}", [
        'severity' => 'critical',
        'estimated_affected_count' => 250,
    ])->assertOk()
        ->assertJsonPath('data.severity', 'critical')
        ->assertJsonPath('data.estimated_affected_count', 250);

    // detected -> assessing.
    postJson("/api/personal-data-incidents/{$incident->ulid}/assess", [
        'containment_actions' => 'Endpoint ekspor dinonaktifkan sementara.',
    ])->assertOk()->assertJsonPath('data.status', 'assessing');

    // Insiden yang sudah assessing tidak boleh dihapus.
    deleteJson("/api/personal-data-incidents/{$incident->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'personal_data_incident.invalid_status');

    // notify wajib minimal satu waktu pemberitahuan dan tidak boleh sebelum deteksi.
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [])
        ->assertJsonValidationErrors('authority_notified_at');
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'authority_notified_at' => $incident->detected_at->copy()->subHour()->toIso8601String(),
    ])->assertJsonValidationErrors('authority_notified_at');

    // assessing -> notified.
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'authority_notified_at' => now()->toIso8601String(),
        'notification_reference' => 'LP-PDP-2026-014',
    ])->assertOk()
        ->assertJsonPath('data.status', 'notified')
        ->assertJsonPath('data.notification_reference', 'LP-PDP-2026-014');

    // Tidak boleh approve-close sebelum ada pengajuan penutupan.
    postJson("/api/personal-data-incidents/{$incident->ulid}/approve-close")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'personal_data_incident.close_request_required');

    // Update tambahan waktu pemberitahuan subjek masih diizinkan sebelum pengajuan tutup.
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'subjects_notified_at' => now()->toIso8601String(),
    ])->assertOk();

    // Ajukan penutupan.
    postJson("/api/personal-data-incidents/{$incident->ulid}/request-close", [])
        ->assertJsonValidationErrors('closure_notes');
    postJson("/api/personal-data-incidents/{$incident->ulid}/request-close", [
        'closure_notes' => 'Root cause ditutup dan verifikasi ulang selesai.',
    ])->assertOk()
        ->assertJsonPath('data.status', 'notified')
        ->assertJsonPath('data.close_pending', true)
        ->assertJsonPath('data.closed_by.id', $initiator->id);

    // Setelah pengajuan tutup, edit dan notify dikunci.
    putJson("/api/personal-data-incidents/{$incident->ulid}", ['severity' => 'low'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');
    postJson("/api/personal-data-incidents/{$incident->ulid}/notify", [
        'notification_reference' => 'UBAH-001',
    ])->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');

    // Pengaju tidak boleh menyetujui penutupannya sendiri.
    postJson("/api/personal-data-incidents/{$incident->ulid}/approve-close")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'personal_data_incident.second_person_required');

    // Orang kedua menyetujui penutupan.
    $approver = pdiActAs(PDI_APPROVE);
    postJson("/api/personal-data-incidents/{$incident->ulid}/approve-close")
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.close_pending', false)
        ->assertJsonPath('data.closed_by.id', $initiator->id)
        ->assertJsonPath('data.close_approved_by.id', $approver->id);

    expect($incident->refresh()->closed_at)->not->toBeNull()
        ->and($incident->closed_by_user_id)->not->toBe($incident->close_approved_by_user_id);

    // Setelah ditutup, perubahan oleh pemegang izin create tetap ditolak.
    Sanctum::actingAs($initiator);
    putJson("/api/personal-data-incidents/{$incident->ulid}", ['severity' => 'low'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'personal_data_incident.invalid_status');
});

it('allows deleting a mistakenly recorded detected incident', function () {
    pdiActAs(PDI_CREATE);
    $incident = pdiCreate();

    deleteJson("/api/personal-data-incidents/{$incident->ulid}")->assertNoContent();
    expect(PersonalDataIncident::query()->whereKey($incident->id)->exists())->toBeFalse();
});

it('separates view, create, and approve_close permissions', function () {
    pdiActAs(PDI_CREATE);
    $incident = pdiCreate();
    $url = "/api/personal-data-incidents/{$incident->ulid}";

    pdiActAs([]);
    getJson('/api/personal-data-incidents')->assertForbidden();
    getJson($url)->assertForbidden();
    get("{$url}/report-pdf")->assertForbidden();

    pdiActAs(PDI_VIEW);
    getJson('/api/personal-data-incidents')->assertOk()->assertJsonPath('meta.total', 1);
    getJson($url)->assertOk();
    get("{$url}/report-pdf")->assertOk();
    postJson('/api/personal-data-incidents', pdiPayload())->assertForbidden();
    putJson($url, ['severity' => 'low'])->assertForbidden();
    deleteJson($url)->assertForbidden();
    foreach (['assess', 'notify', 'request-close', 'approve-close'] as $step) {
        postJson("{$url}/{$step}", [])->assertForbidden();
    }

    pdiActAs(PDI_CREATE);
    postJson("{$url}/approve-close")->assertForbidden();

    pdiActAs(PDI_APPROVE);
    postJson('/api/personal-data-incidents', pdiPayload())->assertForbidden();
    putJson($url, ['severity' => 'low'])->assertForbidden();
    deleteJson($url)->assertForbidden();
    foreach (['assess', 'notify', 'request-close'] as $step) {
        postJson("{$url}/{$step}", [])->assertForbidden();
    }
});

it('enforces company and branch isolation', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $branchB = Branch::factory()->create(['company_id' => $this->company->id]);
    $otherCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

    pdiActAs(PDI_CREATE);
    $companyWide = pdiCreate(['branch_id' => null]);
    $incidentA = pdiCreate(['branch_id' => $branchA->id]);

    // branch_id milik perusahaan lain ditolak 403 sebelum validasi.
    postJson('/api/personal-data-incidents', pdiPayload(['branch_id' => $foreignBranch->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    // Perusahaan lain tidak melihat insiden perusahaan ini (404).
    pdiActAs([...PDI_CREATE, ...PDI_APPROVE], $otherCompany);
    getJson('/api/personal-data-incidents')->assertOk()->assertJsonPath('meta.total', 0);
    getJson("/api/personal-data-incidents/{$incidentA->ulid}")->assertNotFound();
    putJson("/api/personal-data-incidents/{$incidentA->ulid}", ['severity' => 'low'])->assertNotFound();
    deleteJson("/api/personal-data-incidents/{$incidentA->ulid}")->assertNotFound();
    postJson("/api/personal-data-incidents/{$incidentA->ulid}/assess")->assertNotFound();
    get("/api/personal-data-incidents/{$incidentA->ulid}/report-pdf")->assertNotFound();

    // Pengguna cabang B hanya melihat dan membuat insiden cabang B.
    Sanctum::actingAs(CreatesBranchScopedUser::make($branchB->id, PDI_CREATE));
    getJson('/api/personal-data-incidents')->assertOk()->assertJsonPath('meta.total', 0);
    getJson("/api/personal-data-incidents/{$incidentA->ulid}")->assertNotFound();
    getJson("/api/personal-data-incidents/{$companyWide->ulid}")->assertNotFound();

    $ownIncident = pdiCreate(['branch_id' => $branchA->id]);
    expect($ownIncident->branch_id)->toBe($branchB->id);
    getJson('/api/personal-data-incidents')->assertOk()->assertJsonPath('meta.total', 1);
});

it('accepts only ulid in route urls and generates unique numbers per company', function () {
    $otherCompany = Company::factory()->create();

    pdiActAs(PDI_CREATE);
    $first = pdiCreate();

    getJson("/api/personal-data-incidents/{$first->ulid}")->assertOk();
    getJson("/api/personal-data-incidents/{$first->id}")->assertNotFound();
    getJson('/api/personal-data-incidents/' . strtolower((string) Str::ulid()))->assertNotFound();

    pdiActAs(PDI_CREATE, $otherCompany);
    $second = pdiCreate();

    expect($first->incident_number)->toMatch('/^PDI-\d{4}-\d{6}$/')
        ->and($second->incident_number)->toMatch('/^PDI-\d{4}-\d{6}$/')
        ->and($second->company_id)->not->toBe($first->company_id)
        ->and($second->incident_number)->not->toBe($first->incident_number);

    // Indeks unik berlaku per perusahaan: nomor sama di perusahaan lain diperbolehkan, duplikat di perusahaan sama ditolak.
    PersonalDataIncident::query()->create([
        'company_id' => $otherCompany->id,
        'incident_number' => $first->incident_number,
        'title' => 'Nomor identik di perusahaan lain',
        'severity' => 'low',
        'status' => PersonalDataIncident::STATUS_DETECTED,
        'detected_at' => now(),
        'deadline_at' => now()->addHours(72),
        'affected_data_categories' => ['other'],
        'summary' => 'Verifikasi batas indeks unik per perusahaan.',
    ]);

    expect(fn () => PersonalDataIncident::query()->create([
        'company_id' => $this->company->id,
        'incident_number' => $first->incident_number,
        'title' => 'Duplikat di perusahaan yang sama',
        'severity' => 'low',
        'status' => PersonalDataIncident::STATUS_DETECTED,
        'detected_at' => now(),
        'deadline_at' => now()->addHours(72),
        'affected_data_categories' => ['other'],
        'summary' => 'Harus gagal oleh indeks unik perusahaan dan nomor.',
    ]))->toThrow(QueryException::class);
});

it('renders a branded pdf report for an incident', function () {
    pdiActAs(PDI_CREATE);
    $incident = pdiCreate();

    $response = get("/api/personal-data-incidents/{$incident->ulid}/report-pdf")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($response->headers->get('Content-Disposition'))->toContain($incident->incident_number . '.pdf')
        ->and($response->getContent())->toStartWith('%PDF');

    $inline = get("/api/personal-data-incidents/{$incident->ulid}/report-pdf?inline=1")->assertOk();
    expect($inline->headers->get('Content-Disposition'))->toContain('inline');
});

it('searches and filters incidents and does not auto-grant permissions', function () {
    $permissions = Permission::query()
        ->whereIn('name', ['personal_data_incident', 'personal_data_incident.create', 'personal_data_incident.approve_close'])
        ->get()
        ->keyBy('name');

    expect($permissions)->toHaveCount(3)
        ->and($permissions['personal_data_incident.create']->parent_id)->toBe($permissions['personal_data_incident']->id)
        ->and($permissions['personal_data_incident.approve_close']->parent_id)->toBe($permissions['personal_data_incident']->id);

    $plainUser = createCompanyUser($this->company, []);
    expect($plainUser->employee?->permissions()->whereIn('name', [
        'personal_data_incident',
        'personal_data_incident.create',
        'personal_data_incident.approve_close',
    ])->exists())->toBeFalse();
    Sanctum::actingAs($plainUser);
    getJson('/api/personal-data-incidents')->assertForbidden();

    pdiActAs(PDI_CREATE);
    $incident = pdiCreate(['title' => 'Eksposur arsip invoice Q2', 'severity' => 'critical']);

    getJson('/api/personal-data-incidents?search=' . urlencode('invoice Q2'))->assertOk()->assertJsonPath('meta.total', 1);
    getJson('/api/personal-data-incidents?search=' . urlencode($incident->incident_number))->assertOk()->assertJsonPath('meta.total', 1);
    getJson('/api/personal-data-incidents?severity=low')->assertOk()->assertJsonPath('meta.total', 0);
    getJson('/api/personal-data-incidents?severity=critical&status=detected')->assertOk()->assertJsonPath('meta.total', 1);
});
