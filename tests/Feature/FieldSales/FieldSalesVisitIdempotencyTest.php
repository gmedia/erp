<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Http\Middleware\EnsureIdempotentMutation;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * Idempotensi mutasi kunjungan Field Sales (T5C2-PR2b, #1381).
 *
 * Replay antrean offline dengan header `Idempotency-Key` yang sama harus mengembalikan respons
 * tersimpan tanpa menjalankan ulang mutasi: tidak ada kunjungan/foto ganda dan aktivitas tidak
 * tercatat dua kali.
 *
 * @return array{0: Company, 1: Branch}
 */
function fsIdemCompanyWithBranch(): array
{
    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function fsIdemUser(int $branchId): User
{
    return CreatesBranchScopedUser::make(
        $branchId,
        ['field_sales_visit'],
        ['field_sales_visit.create', 'field_sales_visit.edit'],
    );
}

function fsIdemKey(): string
{
    return strtolower((string) Str::ulid());
}

function fsIdemFakeDisks(): string
{
    $targetDisk = PromoteChunkedUploadAction::diskFor('field_sales_visit_photo');

    Storage::fake('local');

    if ($targetDisk !== 'local') {
        Storage::fake($targetDisk);
    }

    return $targetDisk;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fsIdemVisit(int $companyId, int $branchId, int $salesUserId, array $overrides = []): FieldSalesVisit
{
    return FieldSalesVisit::factory()->checkedIn()->create(array_merge([
        'company_id' => $companyId,
        'branch_id' => $branchId,
        'sales_user_id' => $salesUserId,
        'customer_id' => null,
        'crm_lead_id' => null,
    ], $overrides));
}

it('replays check-in without creating a duplicate visit or activity', function () {
    [$company, $branch] = fsIdemCompanyWithBranch();
    $user = fsIdemUser($branch->id);
    Sanctum::actingAs($user);

    $key = fsIdemKey();
    $payload = [
        'branch_id' => $branch->id,
        'check_in_lat' => -6.2,
        'check_in_lng' => 106.8166667,
        'check_in_accuracy_m' => 12.5,
        'consent_given' => true,
        'purpose' => 'Kunjungan rutin',
        'notes' => 'Dari antrean offline',
    ];

    $first = postJson('/api/field-sales/visits', $payload, ['Idempotency-Key' => $key]);
    $first->assertCreated()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false');

    $visitUlid = $first->json('data.ulid');

    $replay = postJson('/api/field-sales/visits', $payload, ['Idempotency-Key' => $key]);
    $replay->assertCreated()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true')
        ->assertJsonPath('data.ulid', $visitUlid)
        ->assertJsonPath('data.status', FieldSalesVisit::STATUS_CHECKED_IN);

    expect(FieldSalesVisit::query()->where('company_id', $company->id)->count())->toBe(1)
        ->and(CrmActivity::query()
            ->where('subject_type', FieldSalesVisit::class)
            ->where('title', 'Field sales visit check-in')
            ->count())->toBe(1);
});

it('rejects a different check-in payload reusing the same Idempotency-Key', function () {
    [, $branch] = fsIdemCompanyWithBranch();
    $user = fsIdemUser($branch->id);
    Sanctum::actingAs($user);

    $key = fsIdemKey();
    $payload = [
        'branch_id' => $branch->id,
        'check_in_lat' => -6.2,
        'check_in_lng' => 106.8166667,
        'consent_given' => true,
        'purpose' => 'Kunjungan pertama',
    ];

    postJson('/api/field-sales/visits', $payload, ['Idempotency-Key' => $key])->assertCreated();

    postJson('/api/field-sales/visits', [...$payload, 'purpose' => 'Kunjungan berbeda'], [
        'Idempotency-Key' => $key,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.payload_mismatch');

    expect(FieldSalesVisit::query()->count())->toBe(1);
});

it('replays check-out without double-applying status or activity', function () {
    [$company, $branch] = fsIdemCompanyWithBranch();
    $user = fsIdemUser($branch->id);
    $visit = fsIdemVisit($company->id, $branch->id, $user->id);
    Sanctum::actingAs($user);

    $key = fsIdemKey();
    $payload = [
        'status' => FieldSalesVisit::STATUS_COMPLETED,
        'check_out_lat' => -6.21,
        'check_out_lng' => 106.82,
        'notes' => 'Kunjungan selesai',
    ];

    $first = patchJson("/api/field-sales/visits/{$visit->ulid}", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $first->assertOk()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false')
        ->assertJsonPath('data.status', FieldSalesVisit::STATUS_COMPLETED);

    $replay = patchJson("/api/field-sales/visits/{$visit->ulid}", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $replay->assertOk()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true')
        ->assertJsonPath('data.status', FieldSalesVisit::STATUS_COMPLETED)
        ->assertJsonPath('data.notes', 'Kunjungan selesai');

    expect($visit->fresh()->status)->toBe(FieldSalesVisit::STATUS_COMPLETED)
        ->and(CrmActivity::query()
            ->where('subject_type', FieldSalesVisit::class)
            ->where('subject_id', $visit->id)
            ->where('title', 'Field sales visit check-out')
            ->count())->toBe(1);
});

it('replays notes update without re-executing the mutation', function () {
    [$company, $branch] = fsIdemCompanyWithBranch();
    $user = fsIdemUser($branch->id);
    $visit = fsIdemVisit($company->id, $branch->id, $user->id);
    Sanctum::actingAs($user);

    $key = fsIdemKey();
    $payload = ['notes' => 'Catatan tindak lanjut offline'];

    $first = patchJson("/api/field-sales/visits/{$visit->ulid}", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $first->assertOk()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false')
        ->assertJsonPath('data.notes', 'Catatan tindak lanjut offline');

    $replay = patchJson("/api/field-sales/visits/{$visit->ulid}", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $replay->assertOk()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true')
        ->assertJsonPath('data.notes', 'Catatan tindak lanjut offline')
        ->assertJsonPath('data.status', FieldSalesVisit::STATUS_CHECKED_IN);

    expect($visit->fresh()->notes)->toBe('Catatan tindak lanjut offline');
});

it('replays photo attachment without creating a duplicate photo or re-promoting the upload', function () {
    [$company, $branch] = fsIdemCompanyWithBranch();
    $user = fsIdemUser($branch->id);
    $visit = fsIdemVisit($company->id, $branch->id, $user->id);
    $targetDisk = fsIdemFakeDisks();
    $upload = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    Sanctum::actingAs($user);

    $key = fsIdemKey();
    $payload = [
        'upload_id' => $upload->id,
        'taken_at' => '2026-12-15 09:00:00',
        'lat' => -6.2005,
        'lng' => 106.817,
    ];

    $first = postJson("/api/field-sales/visits/{$visit->ulid}/photos", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $first->assertCreated()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'false')
        ->assertJsonPath('data.original_name', 'kunjungan.jpg')
        ->assertJsonPath('data.visit.ulid', $visit->ulid);

    $photoUlid = $first->json('data.ulid');

    $replay = postJson("/api/field-sales/visits/{$visit->ulid}/photos", $payload, [
        'Idempotency-Key' => $key,
    ]);
    $replay->assertCreated()
        ->assertHeader(EnsureIdempotentMutation::REPLAY_HEADER, 'true')
        ->assertJsonPath('data.ulid', $photoUlid)
        ->assertJsonPath('data.original_name', 'kunjungan.jpg');

    $photos = FieldSalesVisitPhoto::query()
        ->where('field_sales_visit_id', $visit->id)
        ->get();

    expect($photos)->toHaveCount(1);

    $photo = $photos->firstOrFail();
    $upload->refresh();

    expect($upload->status)->toBe(ChunkedUpload::STATUS_USED)
        ->and($upload->promoted_path)->toBe($photo->path);
    Storage::disk($targetDisk)->assertExists($photo->path);
});
