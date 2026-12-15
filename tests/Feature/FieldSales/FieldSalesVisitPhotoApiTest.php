<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * @return array{0: Company, 1: Branch}
 */
function fieldSalesPhotoCompanyWithBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function fieldSalesPhotoUser(int $branchId): User
{
    return CreatesBranchScopedUser::make(
        $branchId,
        ['field_sales_visit'],
        ['field_sales_visit.edit'],
    );
}

function fieldSalesPhotoVisit(int $companyId, int $branchId, int $salesUserId, string $status = FieldSalesVisit::STATUS_CHECKED_IN): FieldSalesVisit
{
    $factory = $status === FieldSalesVisit::STATUS_CANCELLED
        ? FieldSalesVisit::factory()->cancelled()
        : FieldSalesVisit::factory()->checkedIn();

    return $factory->create([
        'company_id' => $companyId,
        'branch_id' => $branchId,
        'sales_user_id' => $salesUserId,
        'customer_id' => null,
        'crm_lead_id' => null,
    ]);
}

function fieldSalesPhotoFakeDisks(): string
{
    $targetDisk = PromoteChunkedUploadAction::diskFor('field_sales_visit_photo');

    Storage::fake('local');

    if ($targetDisk !== 'local') {
        Storage::fake($targetDisk);
    }

    return $targetDisk;
}

it('mendaftarkan purpose field_sales_visit_photo pada config uploads', function () {
    expect(config('uploads.purposes.field_sales_visit_photo'))
        ->toMatchArray([
            'folder' => 'field-sales/visit-photos',
            'disk' => 'export_private',
            'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
        ]);
});

it('melampirkan foto lewat token chunk upload dan menyimpan metadata', function () {
    [$company, $branch] = fieldSalesPhotoCompanyWithBranch();
    $user = fieldSalesPhotoUser($branch->id);
    $visit = fieldSalesPhotoVisit($company->id, $branch->id, $user->id);
    $targetDisk = fieldSalesPhotoFakeDisks();
    $upload = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

    Sanctum::actingAs($user);

    $response = postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $upload->id,
        'taken_at' => '2026-12-15 09:00:00',
        'lat' => -6.2005,
        'lng' => 106.817,
    ])->assertCreated()
        ->assertJsonPath('data.original_name', 'kunjungan.jpg')
        ->assertJsonPath('data.mime_type', 'image/jpeg')
        ->assertJsonPath('data.size_bytes', strlen('jpeg-bytes'))
        ->assertJsonPath('data.lat', '-6.2005000')
        ->assertJsonPath('data.lng', '106.8170000')
        ->assertJsonPath('data.visit.ulid', $visit->ulid);

    $photo = FieldSalesVisitPhoto::query()
        ->where('ulid', $response->json('data.ulid'))
        ->firstOrFail();

    expect($photo->field_sales_visit_id)->toBe($visit->id)
        ->and($photo->original_name)->toBe('kunjungan.jpg')
        ->and($photo->mime_type)->toBe('image/jpeg')
        ->and($photo->size_bytes)->toBe(strlen('jpeg-bytes'))
        ->and($photo->taken_at)->not->toBeNull()
        ->and($photo->taken_at->format('Y-m-d'))->toBe('2026-12-15')
        ->and($photo->lat)->toBe('-6.2005000')
        ->and($photo->lng)->toBe('106.8170000');

    Storage::disk($targetDisk)->assertExists($photo->path);

    $upload->refresh();

    expect($upload->status)->toBe(ChunkedUpload::STATUS_USED)
        ->and($upload->promoted_path)->toBe($photo->path)
        ->and($upload->used_at)->not->toBeNull();
});

it('menolak token dengan purpose salah, milik user lain, atau sudah dipakai', function () {
    [$company, $branch] = fieldSalesPhotoCompanyWithBranch();
    $user = fieldSalesPhotoUser($branch->id);
    $other = fieldSalesPhotoUser($branch->id);
    $visit = fieldSalesPhotoVisit($company->id, $branch->id, $user->id);
    fieldSalesPhotoFakeDisks();

    Sanctum::actingAs($user);

    $wrongPurpose = completedChunkedUpload($user, 'test', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $wrongPurpose->id,
    ])->assertStatus(422)->assertJsonValidationErrors('upload_id');

    $otherUserToken = completedChunkedUpload($other, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $otherUserToken->id,
    ])->assertStatus(422)->assertJsonValidationErrors('upload_id');

    $valid = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $valid->id,
    ])->assertCreated();

    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $valid->id,
    ])->assertStatus(422)->assertJsonValidationErrors('upload_id');
});

it('menerapkan cakupan dan menolak koordinat invalid atau kunjungan dibatalkan', function () {
    [$companyA, $branchA] = fieldSalesPhotoCompanyWithBranch();
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

    $user = fieldSalesPhotoUser($branchA->id);
    $visit = fieldSalesPhotoVisit($companyA->id, $branchA->id, $user->id);
    $otherBranchVisit = fieldSalesPhotoVisit($companyA->id, $branchA2->id, $user->id);
    $otherCompanyVisit = fieldSalesPhotoVisit($companyB->id, $branchB->id, $user->id);
    $cancelledVisit = fieldSalesPhotoVisit($companyA->id, $branchA->id, $user->id, FieldSalesVisit::STATUS_CANCELLED);
    fieldSalesPhotoFakeDisks();

    Sanctum::actingAs($user);

    $scopeToken = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

    postJson("/api/field-sales/visits/{$otherBranchVisit->ulid}/photos", [
        'upload_id' => $scopeToken->id,
    ])->assertNotFound();

    expect($scopeToken->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

    postJson("/api/field-sales/visits/{$otherCompanyVisit->ulid}/photos", [
        'upload_id' => $scopeToken->id,
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

    $cancelledToken = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    postJson("/api/field-sales/visits/{$cancelledVisit->ulid}/photos", [
        'upload_id' => $cancelledToken->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'field_sales.visit_cancelled');

    $invalidCoordToken = completedChunkedUpload($user, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $invalidCoordToken->id,
        'lat' => 91,
        'lng' => 181,
    ])->assertStatus(422)->assertJsonValidationErrors(['lat', 'lng']);
});

it('menolak rekan cabang non-pemilik dan mengizinkan pemilik atau pengguna view_all_branches melampirkan foto', function () {
    [$company, $branch] = fieldSalesPhotoCompanyWithBranch();
    $owner = fieldSalesPhotoUser($branch->id);
    $colleague = fieldSalesPhotoUser($branch->id);
    $visit = fieldSalesPhotoVisit($company->id, $branch->id, $owner->id);
    fieldSalesPhotoFakeDisks();
    $token = completedChunkedUpload($colleague, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');

    Sanctum::actingAs($colleague);

    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $token->id,
    ])->assertStatus(403)->assertJsonPath('error_code', 'field_sales.visit_not_owner');

    expect($visit->fresh()->photos)->toHaveCount(0)
        ->and($token->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);

    $ownerToken = completedChunkedUpload($owner, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    Sanctum::actingAs($owner);

    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $ownerToken->id,
    ])->assertCreated();

    expect($visit->fresh()->photos)->toHaveCount(1)
        ->and($ownerToken->fresh()->status)->toBe(ChunkedUpload::STATUS_USED);

    $manager = CreatesBranchScopedUser::make($branch->id, ['field_sales_visit'], [
        'field_sales_visit.edit',
        'view_all_branches',
    ]);
    $managerToken = completedChunkedUpload($manager, 'field_sales_visit_photo', 'kunjungan.jpg', 'image/jpeg', 'jpeg-bytes');
    Sanctum::actingAs($manager);

    postJson("/api/field-sales/visits/{$visit->ulid}/photos", [
        'upload_id' => $managerToken->id,
    ])->assertCreated();

    expect($visit->fresh()->photos)->toHaveCount(2)
        ->and($managerToken->fresh()->status)->toBe(ChunkedUpload::STATUS_USED);
});
