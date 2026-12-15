<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\artisan;

uses(RefreshDatabase::class)->group('field-sales');

function fsRetentionWorld(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, ['field_sales_visit'], ['field_sales_visit.create']);

    return [$company, $branch, $user];
}

function fsRetentionVisit(Company $company, Branch $branch, User $user, string $retentionUntil): FieldSalesVisit
{
    return FieldSalesVisit::factory()->completed()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'sales_user_id' => $user->id,
        'retention_until' => $retentionUntil,
    ]);
}

it('menghapus kunjungan kedaluwarsa beserta foto DB dan berkas privat', function () {
    [$company, $branch, $user] = fsRetentionWorld();
    $diskName = PromoteChunkedUploadAction::diskFor('field_sales_visit_photo');
    Storage::fake($diskName);
    $disk = Storage::disk($diskName);

    $expired = fsRetentionVisit($company, $branch, $user, now()->subDay()->toDateString());
    $expiredPath = 'field-sales/visit-photos/expired.jpg';
    $disk->put($expiredPath, 'expired-photo');
    $expiredPhoto = FieldSalesVisitPhoto::factory()->forVisit($expired)->create(['path' => $expiredPath]);

    $today = fsRetentionVisit($company, $branch, $user, now()->toDateString());
    $todayPath = 'field-sales/visit-photos/today.jpg';
    $disk->put($todayPath, 'today-photo');
    $todayPhoto = FieldSalesVisitPhoto::factory()->forVisit($today)->create(['path' => $todayPath]);

    $future = fsRetentionVisit($company, $branch, $user, now()->addMonth()->toDateString());

    artisan('field-sales:prune-expired')
        ->expectsOutputToContain('Expired visits pruned: 1 (photos: 1, files: 1)')
        ->assertSuccessful();

    expect(FieldSalesVisit::query()->whereKey($expired->id)->exists())->toBeFalse()
        ->and(FieldSalesVisitPhoto::query()->whereKey($expiredPhoto->id)->exists())->toBeFalse()
        ->and($disk->exists($expiredPath))->toBeFalse()
        ->and(FieldSalesVisit::query()->whereKey($today->id)->exists())->toBeTrue()
        ->and(FieldSalesVisitPhoto::query()->whereKey($todayPhoto->id)->exists())->toBeTrue()
        ->and($disk->exists($todayPath))->toBeTrue()
        ->and(FieldSalesVisit::query()->whereKey($future->id)->exists())->toBeTrue();
});

it('tidak menghapus data pada mode dry-run', function () {
    [$company, $branch, $user] = fsRetentionWorld();
    $diskName = PromoteChunkedUploadAction::diskFor('field_sales_visit_photo');
    Storage::fake($diskName);
    $disk = Storage::disk($diskName);

    $expired = fsRetentionVisit($company, $branch, $user, now()->subDays(2)->toDateString());
    $path = 'field-sales/visit-photos/expired.jpg';
    $disk->put($path, 'expired-photo');
    $photo = FieldSalesVisitPhoto::factory()->forVisit($expired)->create(['path' => $path]);

    artisan('field-sales:prune-expired --dry-run')
        ->expectsOutputToContain('(dry run)')
        ->assertSuccessful();

    expect(FieldSalesVisit::query()->whereKey($expired->id)->exists())->toBeTrue()
        ->and(FieldSalesVisitPhoto::query()->whereKey($photo->id)->exists())->toBeTrue()
        ->and($disk->exists($path))->toBeTrue();
});
