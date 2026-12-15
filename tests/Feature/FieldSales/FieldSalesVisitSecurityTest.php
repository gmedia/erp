<?php

use App\Actions\FieldSales\CheckInFieldSalesVisitAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Resources\FieldSales\FieldSalesVisitPhotoResource;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * @return array{companyA: Company, companyB: Company, branchA1: Branch, branchA2: Branch, branchB1: Branch}
 */
function fieldSalesSecurityWorld(): array
{
    $companyA = Company::factory()->create([
        'name' => 'PT Sinar Nusantara',
        'is_default' => true,
    ]);
    $companyB = Company::factory()->create([
        'name' => 'PT Bumi Lestari',
        'is_default' => false,
    ]);
    $branchA1 = Branch::factory()->create([
        'company_id' => $companyA->id,
        'name' => 'Kantor Jakarta',
    ]);
    $branchA2 = Branch::factory()->create([
        'company_id' => $companyA->id,
        'name' => 'Cabang Bandung',
    ]);
    $branchB1 = Branch::factory()->create([
        'company_id' => $companyB->id,
        'name' => 'Kantor Surabaya',
    ]);

    return [
        'companyA' => $companyA,
        'companyB' => $companyB,
        'branchA1' => $branchA1,
        'branchA2' => $branchA2,
        'branchB1' => $branchB1,
    ];
}

/**
 * @param  array<int, string>  $basePermissions
 * @param  array<int, string>  $extraPermissions
 */
function fieldSalesSecurityUser(
    Branch $branch,
    array $basePermissions = ['field_sales_visit'],
    array $extraPermissions = [],
): User {
    return CreatesBranchScopedUser::make($branch->id, $basePermissions, $extraPermissions);
}

/**
 * @param  array<int, string>  $extraPermissions
 */
function fieldSalesSecurityFullUser(Branch $branch, array $extraPermissions = []): User
{
    return fieldSalesSecurityUser($branch, ['field_sales_visit'], [
        'field_sales_visit.create',
        'field_sales_visit.edit',
        ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fieldSalesSecurityVisit(
    Company $company,
    Branch $branch,
    User $salesUser,
    array $overrides = [],
): FieldSalesVisit {
    $status = $overrides['status'] ?? FieldSalesVisit::STATUS_CHECKED_IN;
    $factory = match ($status) {
        FieldSalesVisit::STATUS_COMPLETED => FieldSalesVisit::factory()->completed(),
        FieldSalesVisit::STATUS_CANCELLED => FieldSalesVisit::factory()->cancelled(),
        default => FieldSalesVisit::factory()->checkedIn(),
    };

    return $factory->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'sales_user_id' => $salesUser->id,
        'customer_id' => null,
        'crm_lead_id' => null,
        'check_in_at' => '2026-12-15 08:00:00',
        'check_in_lat' => -6.2,
        'check_in_lng' => 106.8,
        'check_in_accuracy_m' => 10.5,
        'check_out_at' => $status === FieldSalesVisit::STATUS_COMPLETED ? '2026-12-15 10:00:00' : null,
        'check_out_lat' => $status === FieldSalesVisit::STATUS_COMPLETED ? -6.21 : null,
        'check_out_lng' => $status === FieldSalesVisit::STATUS_COMPLETED ? 106.82 : null,
        'consent_given_at' => '2026-12-15 08:00:00',
        'retention_until' => '2028-12-15',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fieldSalesSecurityPhoto(FieldSalesVisit $visit, array $overrides = []): FieldSalesVisitPhoto
{
    return FieldSalesVisitPhoto::factory()->forVisit($visit)->create(array_merge([
        'path' => 'field-sales/visit-photos/kunjungan-' . $visit->ulid . '.jpg',
        'original_name' => 'kunjungan-' . $visit->ulid . '.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 512000,
        'taken_at' => '2026-12-15 08:15:00',
        'lat' => -6.2005,
        'lng' => 106.8005,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fieldSalesSecurityPayload(int $branchId, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branchId,
        'check_in_lat' => -6.2088,
        'check_in_lng' => 106.8456,
        'check_in_accuracy_m' => 8.5,
        'consent_given' => true,
        'purpose' => 'Kunjungan rutin pelanggan',
    ], $overrides);
}

function fieldSalesSecurityFakeDisks(): string
{
    $targetDisk = PromoteChunkedUploadAction::diskFor('field_sales_visit_photo');

    Storage::fake('local');

    if ($targetDisk !== 'local') {
        Storage::fake($targetDisk);
    }

    return $targetDisk;
}

function fieldSalesSecurityExpectApiError(callable $callback, int $status, string $errorCode): void
{
    try {
        $callback();
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe($status)
            ->and($exception->errorCode)->toBe($errorCode);

        return;
    }

    test()->fail('Expected ApiErrorException was not thrown.');
}

describe('isolasi lintas perusahaan Field Sales', function () {
    it('tidak pernah menampilkan atau mengakses kunjungan dan foto perusahaan lain', function () {
        $world = fieldSalesSecurityWorld();
        $userA = fieldSalesSecurityFullUser($world['branchA1']);
        $userB = fieldSalesSecurityFullUser($world['branchB1']);

        $visitA = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $userA);
        $photoA = fieldSalesSecurityPhoto($visitA);
        $visitB = fieldSalesSecurityVisit($world['companyB'], $world['branchB1'], $userB);
        $photoB = fieldSalesSecurityPhoto($visitB);

        fieldSalesSecurityFakeDisks();
        Sanctum::actingAs($userA);

        $list = getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $visitA->ulid)
            ->assertJsonPath('data.0.photos.0.ulid', $photoA->ulid);

        expect($list->getContent())
            ->toContain($photoA->original_name)
            ->not->toContain($visitB->ulid)
            ->not->toContain($photoB->ulid)
            ->not->toContain($photoB->original_name);

        getJson("/api/field-sales/visits/{$visitA->ulid}")
            ->assertOk()
            ->assertJsonPath('data.photos.0.ulid', $photoA->ulid)
            ->assertJsonPath('data.photos.0.original_name', $photoA->original_name);

        getJson("/api/field-sales/visits/{$visitB->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden')
            ->assertJsonMissingPath('data');

        patchJson("/api/field-sales/visits/{$visitB->ulid}", ['notes' => 'Upaya lintas perusahaan'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        $token = completedChunkedUpload($userA, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

        postJson("/api/field-sales/visits/{$visitB->ulid}/photos", [
            'upload_id' => $token->id,
        ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($token->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        getJson('/api/field-sales/visits?sales_user_id=' . $userB->id . '&status=checked_in')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        Sanctum::actingAs($userB);

        $listB = getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $visitB->ulid)
            ->assertJsonPath('data.0.photos.0.ulid', $photoB->ulid);

        expect($listB->getContent())
            ->not->toContain($visitA->ulid)
            ->not->toContain($photoA->ulid)
            ->not->toContain($photoA->original_name);
    });

    it('view_all_branches tetap dibatasi perusahaan aktif', function () {
        $world = fieldSalesSecurityWorld();
        $viewer = fieldSalesSecurityUser($world['branchA1'], [
            'field_sales_visit',
            'view_all_branches',
        ], [
            'field_sales_visit.create',
            'field_sales_visit.edit',
        ]);

        $visitA1 = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $viewer);
        $visitA2 = fieldSalesSecurityVisit($world['companyA'], $world['branchA2'], $viewer, [
            'check_in_at' => '2026-12-14 08:00:00',
        ]);
        $visitB = fieldSalesSecurityVisit($world['companyB'], $world['branchB1'], $viewer);

        Sanctum::actingAs($viewer);

        $list = getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        expect($list->getContent())
            ->not->toContain($visitB->ulid)
            ->and(collect($list->json('data'))->pluck('ulid')->all())
            ->toContain($visitA1->ulid)
            ->toContain($visitA2->ulid);

        getJson('/api/field-sales/visits?branch_id=' . $world['branchA2']->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $visitA2->ulid);

        getJson('/api/field-sales/visits?branch_id=' . $world['branchB1']->id)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        getJson("/api/field-sales/visits/{$visitB->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(FieldSalesVisit::query()->where('company_id', $world['companyA']->id)->count())->toBe(2)
            ->and(FieldSalesVisit::query()->where('company_id', $world['companyB']->id)->count())->toBe(1)
            ->and($visitA1->company_id)->toBe($world['companyA']->id);
    });
});

describe('isolasi cabang Field Sales', function () {
    it('mengembalikan 404 untuk kunjungan cabang lain dan daftar hanya cabang sendiri', function () {
        $world = fieldSalesSecurityWorld();
        $user = fieldSalesSecurityFullUser($world['branchA1']);
        $otherBranchUser = fieldSalesSecurityFullUser($world['branchA2']);

        $ownVisit = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $user);
        $otherBranchVisit = fieldSalesSecurityVisit($world['companyA'], $world['branchA2'], $otherBranchUser);
        $otherCompanyVisit = fieldSalesSecurityVisit($world['companyB'], $world['branchB1'], $user);

        fieldSalesSecurityFakeDisks();
        Sanctum::actingAs($user);

        getJson('/api/field-sales/visits')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownVisit->ulid);

        getJson('/api/field-sales/visits?branch_id=' . $world['branchA2']->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownVisit->ulid);

        getJson('/api/field-sales/visits?branch_id=' . $world['branchB1']->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownVisit->ulid);

        getJson("/api/field-sales/visits/{$otherBranchVisit->ulid}")
            ->assertNotFound();

        patchJson("/api/field-sales/visits/{$otherBranchVisit->ulid}", ['notes' => 'Upaya lintas cabang'])
            ->assertNotFound();

        $token = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

        postJson("/api/field-sales/visits/{$otherBranchVisit->ulid}/photos", [
            'upload_id' => $token->id,
        ])->assertNotFound();

        expect($token->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        getJson("/api/field-sales/visits/{$otherCompanyVisit->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

describe('otorisasi foto Field Sales', function () {
    it('membatasi lampiran foto pada perusahaan, cabang, izin edit, dan status kunjungan', function () {
        $world = fieldSalesSecurityWorld();
        $owner = fieldSalesSecurityFullUser($world['branchA1']);
        $visit = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $owner);
        $existingPhoto = fieldSalesSecurityPhoto($visit);

        fieldSalesSecurityFakeDisks();

        $viewer = fieldSalesSecurityUser($world['branchA1'], ['field_sales_visit'], []);
        Sanctum::actingAs($viewer);

        getJson("/api/field-sales/visits/{$visit->ulid}")
            ->assertOk()
            ->assertJsonPath('data.photos.0.ulid', $existingPhoto->ulid)
            ->assertJsonPath('data.photos.0.original_name', $existingPhoto->original_name);

        $viewerToken = completedChunkedUpload($viewer, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
            'upload_id' => $viewerToken->id,
        ])->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Tidak boleh'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        expect($viewerToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        $noPermission = createTestUserWithPermissions([]);
        Sanctum::actingAs($noPermission);

        getJson('/api/field-sales/visits')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');
        getJson("/api/field-sales/visits/{$visit->ulid}")->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');
        postJson("/api/field-sales/visits/{$visit->ulid}/photos", ['upload_id' => $viewerToken->id])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $colleague = fieldSalesSecurityFullUser($world['branchA1']);
        $colleagueToken = completedChunkedUpload($colleague, 'field_sales_visit_photo', 'kunjungan-kolega.jpg', 'image/jpeg', 'jpeg-bytes');
        Sanctum::actingAs($colleague);

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
            'upload_id' => $colleagueToken->id,
            'lat' => -6.2005,
            'lng' => 106.8005,
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'field_sales.visit_not_owner');

        expect($colleagueToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        $manager = fieldSalesSecurityUser($world['branchA1'], ['field_sales_visit'], [
            'field_sales_visit.edit',
            'view_all_branches',
        ]);
        $managerToken = completedChunkedUpload($manager, 'field_sales_visit_photo', 'kunjungan-kolega.jpg', 'image/jpeg', 'jpeg-bytes');
        Sanctum::actingAs($manager);

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
            'upload_id' => $managerToken->id,
            'lat' => -6.2005,
            'lng' => 106.8005,
        ])->assertCreated()
            ->assertJsonPath('data.original_name', 'kunjungan-kolega.jpg')
            ->assertJsonPath('data.lat', '-6.2005000')
            ->assertJsonPath('data.lng', '106.8005000');

        $otherBranchUser = fieldSalesSecurityFullUser($world['branchA2']);
        $otherBranchToken = completedChunkedUpload($otherBranchUser, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
        Sanctum::actingAs($otherBranchUser);

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
            'upload_id' => $otherBranchToken->id,
        ])->assertNotFound();

        expect($otherBranchToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        $otherCompanyUser = fieldSalesSecurityFullUser($world['branchB1']);
        $otherCompanyToken = completedChunkedUpload($otherCompanyUser, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
        Sanctum::actingAs($otherCompanyUser);

        postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
            'upload_id' => $otherCompanyToken->id,
        ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($otherCompanyToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        $cancelledVisit = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $owner, [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'check_in_at' => '2026-12-14 08:00:00',
        ]);
        $cancelledToken = completedChunkedUpload($owner, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
        Sanctum::actingAs($owner);

        postJson("/api/field-sales/visits/{$cancelledVisit->ulid}/photos", [
            'upload_id' => $cancelledToken->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'field_sales.visit_cancelled');

        expect($cancelledToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);
    });

    it('tidak mengekspos koordinat foto tanpa izin field_sales_visit', function () {
        $world = fieldSalesSecurityWorld();
        $owner = fieldSalesSecurityFullUser($world['branchA1']);
        $visit = fieldSalesSecurityVisit($world['companyA'], $world['branchA1'], $owner);
        $photo = fieldSalesSecurityPhoto($visit);

        $request = Request::create('/api/field-sales/visits/' . $visit->ulid, 'GET');

        $request->setUserResolver(fn (): User => createTestUserWithPermissions([]));
        $withoutPermission = (new FieldSalesVisitPhotoResource($photo))->toArray($request);

        expect($withoutPermission)->not->toHaveKeys(['lat', 'lng'])
            ->and($withoutPermission)->toHaveKeys(['ulid', 'path', 'original_name', 'mime_type', 'size_bytes']);

        $request->setUserResolver(fn (): User => fieldSalesSecurityUser($world['branchA1'], ['field_sales_visit'], []));
        $withPermission = (new FieldSalesVisitPhotoResource($photo))->toArray($request);

        expect($withPermission)->toHaveKeys(['lat', 'lng'])
            ->and($withPermission['lat'])->toBe('-6.2005000')
            ->and($withPermission['lng'])->toBe('106.8005000');
    });
});

describe('consent dan retensi UU PDP Field Sales', function () {
    it('menolak check-in tanpa persetujuan dan tidak membuat kunjungan', function () {
        $world = fieldSalesSecurityWorld();
        $user = fieldSalesSecurityFullUser($world['branchA1']);
        Sanctum::actingAs($user);

        $invalidConsents = [
            ['consent_given' => false],
            ['consent_given' => 0],
            ['consent_given' => '0'],
            ['consent_given' => 'false'],
            ['consent_given' => ''],
            ['consent_given' => null],
        ];

        foreach ($invalidConsents as $override) {
            postJson('/api/field-sales/visits', fieldSalesSecurityPayload($world['branchA1']->id, $override))
                ->assertStatus(422)
                ->assertJsonValidationErrors('consent_given');
        }

        $missingConsent = fieldSalesSecurityPayload($world['branchA1']->id);
        unset($missingConsent['consent_given']);

        postJson('/api/field-sales/visits', $missingConsent)
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent_given');

        expect(FieldSalesVisit::query()->count())->toBe(0);
    });

    it('mencatat consent_given_at dan retention_until sesuai konfigurasi', function () {
        $world = fieldSalesSecurityWorld();
        $user = fieldSalesSecurityFullUser($world['branchA1']);
        Sanctum::actingAs($user);

        config(['field_sales.retention_months' => 24]);

        $response = postJson('/api/field-sales/visits', fieldSalesSecurityPayload($world['branchA1']->id, [
            'check_in_at' => '2026-12-15 08:30:00',
        ]))->assertCreated()
            ->assertJsonPath('data.retention_until', '2028-12-15');

        $visit = FieldSalesVisit::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

        expect($visit->consent_given_at)->not->toBeNull()
            ->and($visit->consent_given_at?->format('Y-m-d H:i:s'))->toBe('2026-12-15 08:30:00')
            ->and($visit->retention_until?->format('Y-m-d'))->toBe('2028-12-15');

        $visit->update(['status' => FieldSalesVisit::STATUS_COMPLETED]);
        config(['field_sales.retention_months' => 12]);

        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($world['branchA1']->id, [
            'check_in_at' => '2026-12-15 09:00:00',
        ]))->assertCreated()
            ->assertJsonPath('data.retention_until', '2027-12-15');

        FieldSalesVisit::query()->where('sales_user_id', $user->id)->update([
            'status' => FieldSalesVisit::STATUS_COMPLETED,
        ]);
        config(['field_sales.retention_months' => 0]);

        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($world['branchA1']->id, [
            'check_in_at' => '2026-12-15 10:00:00',
        ]))->assertCreated()
            ->assertJsonPath('data.retention_until', '2028-12-15');
    });

    it('menegakkan consent dan koordinat di Action sebagai pertahanan kedua', function () {
        $world = fieldSalesSecurityWorld();
        $user = fieldSalesSecurityFullUser($world['branchA1']);
        $branch = $world['branchA1'];
        $action = app(CheckInFieldSalesVisitAction::class);

        fieldSalesSecurityExpectApiError(
            fn () => $action->execute($branch, [
                'consent_given' => false,
                'check_in_lat' => -6.2,
                'check_in_lng' => 106.8,
            ], $user),
            422,
            'field_sales.consent_required',
        );

        fieldSalesSecurityExpectApiError(
            fn () => $action->execute($branch, [
                'consent_given' => true,
                'check_in_lat' => 91,
                'check_in_lng' => 106.8,
            ], $user),
            422,
            'field_sales.invalid_coordinates',
        );

        fieldSalesSecurityExpectApiError(
            fn () => $action->execute($branch, [
                'consent_given' => true,
                'check_in_lat' => -6.2,
                'check_in_lng' => 106.8,
                'check_in_accuracy_m' => 100001,
            ], $user),
            422,
            'field_sales.invalid_coordinates',
        );

        fieldSalesSecurityExpectApiError(
            fn () => $action->execute($branch, [
                'consent_given' => true,
                'check_in_lat' => NAN,
                'check_in_lng' => 106.8,
            ], $user),
            422,
            'field_sales.invalid_coordinates',
        );

        expect(FieldSalesVisit::query()->count())->toBe(0);
    });
});

describe('validasi koordinat edge cases Field Sales', function () {
    it('menerima batas lintang dan bujur yang valid', function () {
        $world = fieldSalesSecurityWorld();
        $branch = $world['branchA1'];

        $cases = [
            [-90, -180, '-90.0000000', '-180.0000000'],
            [90, 180, '90.0000000', '180.0000000'],
            [0, 0, '0.0000000', '0.0000000'],
        ];

        foreach ($cases as $index => [$lat, $lng, $expectedLat, $expectedLng]) {
            $user = fieldSalesSecurityFullUser($branch);
            Sanctum::actingAs($user);

            postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id, [
                'check_in_lat' => $lat,
                'check_in_lng' => $lng,
                'check_in_accuracy_m' => 0,
                'check_in_at' => '2026-12-15 0' . ($index + 1) . ':00:00',
            ]))->assertCreated()
                ->assertJsonPath('data.check_in_lat', $expectedLat)
                ->assertJsonPath('data.check_in_lng', $expectedLng)
                ->assertJsonPath('data.check_in_accuracy_m', '0.00');
        }
    });

    it('menolak koordinat dan akurasi di luar batas atau bukan angka', function () {
        $world = fieldSalesSecurityWorld();
        $branch = $world['branchA1'];
        $user = fieldSalesSecurityFullUser($branch);
        Sanctum::actingAs($user);

        $invalidPayloads = [
            ['check_in_lat' => 90.0000001],
            ['check_in_lat' => -90.0000001],
            ['check_in_lng' => 180.0000001],
            ['check_in_lng' => -180.0000001],
            ['check_in_lat' => 'abc'],
            ['check_in_lat' => ''],
            ['check_in_lat' => null],
            ['check_in_lat' => [1]],
            ['check_in_lat' => true],
            ['check_in_lng' => 'abc'],
            ['check_in_lng' => [1]],
            ['check_in_accuracy_m' => -0.01],
            ['check_in_accuracy_m' => 100000.01],
            ['check_in_accuracy_m' => 'abc'],
        ];

        foreach ($invalidPayloads as $override) {
            $key = (string) array_key_first($override);

            postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id, $override))
                ->assertStatus(422)
                ->assertJsonValidationErrors($key);
        }

        $missingLat = fieldSalesSecurityPayload($branch->id);
        unset($missingLat['check_in_lat']);
        postJson('/api/field-sales/visits', $missingLat)
            ->assertStatus(422)
            ->assertJsonValidationErrors('check_in_lat');

        $missingLng = fieldSalesSecurityPayload($branch->id);
        unset($missingLng['check_in_lng']);
        postJson('/api/field-sales/visits', $missingLng)
            ->assertStatus(422)
            ->assertJsonValidationErrors('check_in_lng');

        expect(FieldSalesVisit::query()->count())->toBe(0);
    });

    it('memvalidasi koordinat check-out dan foto pada batas tepi', function () {
        $world = fieldSalesSecurityWorld();
        $branch = $world['branchA1'];
        $owner = fieldSalesSecurityFullUser($branch);
        $visit = fieldSalesSecurityVisit($world['companyA'], $branch, $owner);
        Sanctum::actingAs($owner);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => 90.0000001,
            'check_out_lng' => -180.0000001,
        ])->assertStatus(422)->assertJsonValidationErrors(['check_out_lat', 'check_out_lng']);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
        ])->assertStatus(422)->assertJsonValidationErrors(['check_out_lat', 'check_out_lng']);

        patchJson("/api/field-sales/visits/{$visit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => -90,
            'check_out_lng' => 180,
        ])->assertOk()
            ->assertJsonPath('data.check_out_lat', '-90.0000000')
            ->assertJsonPath('data.check_out_lng', '180.0000000');

        fieldSalesSecurityFakeDisks();

        $photoVisit = fieldSalesSecurityVisit($world['companyA'], $branch, $owner, [
            'check_in_at' => '2026-12-14 08:00:00',
        ]);
        $token = completedChunkedUpload($owner, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

        postJson("/api/field-sales/visits/{$photoVisit->ulid}/photos", [
            'upload_id' => $token->id,
            'lat' => 90.1,
            'lng' => -180.1,
        ])->assertStatus(422)->assertJsonValidationErrors(['lat', 'lng']);

        expect($token->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

        postJson("/api/field-sales/visits/{$photoVisit->ulid}/photos", [
            'upload_id' => $token->id,
            'lat' => -90,
            'lng' => 180,
        ])->assertCreated()
            ->assertJsonPath('data.lat', '-90.0000000')
            ->assertJsonPath('data.lng', '180.0000000');
    });
});

describe('gating izin Field Sales', function () {
    it('menolak 403 tanpa izin induk atau izin aksi yang sesuai', function () {
        $world = fieldSalesSecurityWorld();
        $branch = $world['branchA1'];
        $owner = fieldSalesSecurityFullUser($branch);
        $visit = fieldSalesSecurityVisit($world['companyA'], $branch, $owner);

        fieldSalesSecurityFakeDisks();

        $noPermission = createTestUserWithPermissions([]);
        Sanctum::actingAs($noPermission);

        getJson('/api/field-sales/visits')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        getJson("/api/field-sales/visits/{$visit->ulid}")
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Tidak boleh'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        postJson("/api/field-sales/visits/{$visit->ulid}/photos", ['upload_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $editWithoutParent = createTestUserWithPermissions(['field_sales_visit.edit']);
        Sanctum::actingAs($editWithoutParent);

        getJson('/api/field-sales/visits')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Tidak boleh'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $viewer = fieldSalesSecurityUser($branch, ['field_sales_visit'], []);
        Sanctum::actingAs($viewer);

        getJson('/api/field-sales/visits')->assertOk();
        getJson("/api/field-sales/visits/{$visit->ulid}")->assertOk();
        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Tidak boleh'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        postJson("/api/field-sales/visits/{$visit->ulid}/photos", ['upload_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $creator = fieldSalesSecurityUser($branch, ['field_sales_visit'], ['field_sales_visit.create']);
        Sanctum::actingAs($creator);

        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id))->assertCreated();
        patchJson("/api/field-sales/visits/{$visit->ulid}", ['notes' => 'Tidak boleh'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
        postJson("/api/field-sales/visits/{$visit->ulid}/photos", ['upload_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        $editor = fieldSalesSecurityUser($branch, ['field_sales_visit'], ['field_sales_visit.edit']);
        $editVisit = fieldSalesSecurityVisit($world['companyA'], $branch, $editor);
        Sanctum::actingAs($editor);

        $token = completedChunkedUpload($editor, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

        postJson("/api/field-sales/visits/{$editVisit->ulid}/photos", [
            'upload_id' => $token->id,
        ])->assertCreated();

        patchJson("/api/field-sales/visits/{$editVisit->ulid}", [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'check_out_lat' => -6.21,
            'check_out_lng' => 106.82,
        ])->assertOk()->assertJsonPath('data.status', FieldSalesVisit::STATUS_COMPLETED);

        postJson('/api/field-sales/visits', fieldSalesSecurityPayload($branch->id))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
    });
});
