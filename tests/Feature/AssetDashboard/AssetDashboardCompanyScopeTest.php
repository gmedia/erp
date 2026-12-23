<?php

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetMaintenance;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('asset-dashboard');

/**
 * Aset aktif milik $branch yang muncul di setiap angka, grafik, dan daftar dasbor.
 */
function adcsAsset(Branch $branch, string $code, int $bookValue, string $condition, AssetCategory $category): Asset
{
    $asset = Asset::factory()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'asset_code' => $code,
        'asset_category_id' => $category->id,
        'status' => 'active',
        'condition' => $condition,
        'purchase_cost' => $bookValue + 100000,
        'book_value' => $bookValue,
        'accumulated_depreciation' => 100000,
        'warranty_end_date' => now()->addDays(10)->toDateString(),
    ]);
    AssetMaintenance::factory()->create([
        'asset_id' => $asset->id,
        'status' => 'scheduled',
        'scheduled_at' => now()->addDays(5),
    ]);

    return $asset;
}

/**
 * Seluruh isi dasbor dalam bentuk ringkas.
 *
 * @param  array<string, string>  $headers
 * @return array<string, mixed>
 */
function adcsDashboard(array $headers = []): array
{
    $json = getJson('/api/asset-dashboard/data', $headers)->assertOk()->json();

    return [
        'summary' => $json['summary'],
        'active' => collect($json['status_distribution'])->firstWhere('id', 'active')['count'],
        'categories' => collect($json['category_distribution'])->pluck('count', 'name')->all(),
        'conditions' => collect($json['condition_overview'])->pluck('count', 'id')->all(),
        'maintenances' => collect($json['recent_maintenances'])->pluck('asset_code')->sort()->values()->all(),
        'warranties' => collect($json['warranty_alerts'])->pluck('asset_code')->sort()->values()->all(),
    ];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->laptop = AssetCategory::factory()->create(['name' => 'Laptop']);
    $this->vehicle = AssetCategory::factory()->create(['name' => 'Kendaraan']);

    adcsAsset($this->branchA, 'FA-2026-0001', 1000000, 'good', $this->laptop);
    adcsAsset($this->branchB, 'FA-2026-0002', 5000000, 'damaged', $this->vehicle);
    adcsAsset($this->branchB, 'FA-2026-0003', 7000000, 'damaged', $this->vehicle);

    $this->dashboardA = [
        'summary' => [
            'total_assets' => 1,
            'total_purchase_cost' => 1100000,
            'total_book_value' => 1000000,
            'total_accumulated_depreciation' => 100000,
        ],
        'active' => 1,
        'categories' => ['Laptop' => 1],
        'conditions' => ['good' => 1, 'needs_repair' => 0, 'damaged' => 0],
        'maintenances' => ['FA-2026-0001'],
        'warranties' => ['FA-2026-0001'],
    ];
    $this->dashboardB = [
        'summary' => [
            'total_assets' => 2,
            'total_purchase_cost' => 12200000,
            'total_book_value' => 12000000,
            'total_accumulated_depreciation' => 200000,
        ],
        'active' => 2,
        'categories' => ['Kendaraan' => 2],
        'conditions' => ['good' => 0, 'needs_repair' => 0, 'damaged' => 2],
        'maintenances' => ['FA-2026-0002', 'FA-2026-0003'],
        'warranties' => ['FA-2026-0002', 'FA-2026-0003'],
    ];
});

test('angka, grafik, dan daftar hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['asset']));
    expect(adcsDashboard())->toEqual($this->dashboardA);

    Sanctum::actingAs(createCompanyUser($this->companyB, ['asset']));
    expect(adcsDashboard())->toEqual($this->dashboardB);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['asset', 'view_all_companies']));
    expect(adcsDashboard())->toEqual($this->dashboardA)
        ->and(adcsDashboard($companyB))->toEqual($this->dashboardB);

    Sanctum::actingAs(createCompanyUser($this->companyA, ['asset']));
    getJson('/api/asset-dashboard/data', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('aset lama tanpa company_id masuk ke perusahaan default', function () {
    Asset::query()->where('asset_code', 'FA-2026-0001')->update(['company_id' => null]);

    Sanctum::actingAs(createCompanyUser($this->companyA, ['asset']));
    expect(adcsDashboard())->toEqual($this->dashboardA);

    Sanctum::actingAs(createCompanyUser($this->companyB, ['asset']));
    expect(adcsDashboard())->toEqual($this->dashboardB);
});

test('batas cabang tetap berlaku di dalam perusahaan', function () {
    adcsAsset(Branch::factory()->create(['company_id' => $this->companyA->id]), 'FA-2026-0004', 9000000, 'good', $this->laptop);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, ['asset']));
    expect(adcsDashboard())->toEqual($this->dashboardA);
});
