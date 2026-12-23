<?php

use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetMovement;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branch-isolation');

const AMBS_PERMISSIONS = ['asset_movement', 'asset_movement.create', 'asset_movement.edit', 'asset_movement.delete'];

dataset('pengguna mutasi semua cabang', ['view_all_branches', 'tanpa cabang']);

function ambsMovement(?Branch $from, ?Branch $to, array $attributes = []): AssetMovement
{
    return AssetMovement::factory()->create([
        'asset_id' => Asset::factory()->create(['branch_id' => ($to ?? $from)->id])->id,
        'movement_type' => 'transfer',
        'from_branch_id' => $from?->id,
        'to_branch_id' => $to?->id,
        'reference' => 'BAST-2026-0001',
        ...$attributes,
    ]);
}

function ambsActingAsAllBranches(string $kind): void
{
    Sanctum::actingAs($kind === 'view_all_branches'
        ? CreatesBranchScopedUser::make(test()->branchA->id, AMBS_PERMISSIONS, ['view_all_branches'])
        : createCompanyUser(test()->company, AMBS_PERMISSIONS));
}

/**
 * @return list<int>
 */
function ambsListedIds(string $query = ''): array
{
    return collect(getJson("/api/asset-movements?per_page=100{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
}

/**
 * @return list<int>
 */
function ambsExportedIds(array $filters = []): array
{
    Excel::fake();
    $filename = postJson('/api/asset-movements/export', $filters)->assertOk()->json('filename');
    $ids = [];
    Excel::assertStored("exports/{$filename}", 'public', function (object $export) use (&$ids): bool {
        $ids = $export->query()->pluck('id')->sort()->values()->all();

        return true;
    });

    return $ids;
}

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    [$this->branchA, $this->branchB, $this->branchC] = Branch::factory()->count(3)->create(['company_id' => $this->company->id])->all();
    $this->between = ambsMovement($this->branchA, $this->branchB);
    $this->acquiredB = ambsMovement(null, $this->branchB, ['movement_type' => 'acquired']);
    $this->insideC = ambsMovement($this->branchC, null, ['movement_type' => 'assign']);
});

test('mutasi antar cabang tampil di daftar dan ekspor cabang asal dan tujuan saja', function () {
    $visible = [
        [$this->branchA, [$this->between->id]],
        [$this->branchB, [$this->between->id, $this->acquiredB->id]],
        [$this->branchC, [$this->insideC->id]],
    ];

    foreach ($visible as [$branch, $expected]) {
        Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, AMBS_PERMISSIONS));

        // Pencarian melewati filter lanjutan, jadi batas cabang harus tetap berlaku.
        expect(ambsListedIds())->toBe($expected)
            ->and(ambsListedIds('&search=BAST-2026'))->toBe($expected)
            ->and(ambsListedIds("&branch_id={$this->branchB->id}"))->toBe($expected)
            ->and(ambsExportedIds())->toBe($expected)
            ->and(ambsExportedIds(['search' => 'BAST-2026']))->toBe($expected)
            ->and(ambsExportedIds(['branch_id' => $this->branchB->id]))->toBe($expected);
    }
});

test('kedua cabang bisa membuka dan mengubah mutasinya, cabang ketiga 404', function () {
    $url = "/api/asset-movements/{$this->between->ulid}";

    foreach ([$this->branchA, $this->branchB] as $branch) {
        Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, AMBS_PERMISSIONS));
        getJson($url)->assertOk()->assertJsonPath('data.id', $this->between->id);
        putJson($url, ['moved_at' => '2026-03-05', 'notes' => "Diterima {$branch->id}"])->assertOk();
        expect($this->between->fresh()->notes)->toBe("Diterima {$branch->id}");
    }

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchC->id, AMBS_PERMISSIONS));
    getJson($url)->assertNotFound();
    putJson($url, ['moved_at' => '2026-03-05', 'notes' => 'Diubah cabang lain'])->assertNotFound();
    deleteJson($url)->assertNotFound();
    expect($this->between->fresh()->notes)->toBe("Diterima {$this->branchB->id}");

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, AMBS_PERMISSIONS));
    deleteJson($url)->assertOk();
    expect($this->between->fresh())->toBeNull();
});

test('pengguna satu cabang hanya memutasi aset cabangnya, boleh ke cabang dan karyawan lain', function () {
    $receiver = Employee::factory()->create();
    Employment::factory()->create(['employee_id' => $receiver->id, 'company_id' => $this->company->id, 'branch_id' => $this->branchB->id]);
    $own = Asset::factory()->create(['branch_id' => $this->branchA->id]);
    $other = Asset::factory()->create(['branch_id' => $this->branchC->id]);
    $payload = fn (Asset $asset): array => [
        'asset_id' => $asset->id,
        'movement_type' => 'transfer',
        'moved_at' => '2026-03-05',
        'to_branch_id' => $this->branchB->id,
        'to_location_id' => AssetLocation::factory()->create(['branch_id' => $this->branchB->id])->id,
        'to_employee_id' => $receiver->id,
    ];
    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, AMBS_PERMISSIONS));

    postJson('/api/asset-movements', $payload($other))->assertNotFound();
    expect($other->fresh()->branch_id)->toBe($this->branchC->id)
        ->and(AssetMovement::query()->where('asset_id', $other->id)->exists())->toBeFalse();

    $id = postJson('/api/asset-movements', $payload($own))->assertCreated()->json('data.id');
    $movement = AssetMovement::query()->findOrFail($id);
    expect($movement->from_branch_id)->toBe($this->branchA->id)
        ->and($movement->to_branch_id)->toBe($this->branchB->id)
        ->and($movement->to_employee_id)->toBe($receiver->id);
});

test('pemegang view_all_branches dan pengguna tanpa cabang melihat dan mengelola semua mutasi', function (string $kind) {
    ambsActingAsAllBranches($kind);
    $all = [$this->between->id, $this->acquiredB->id, $this->insideC->id];
    $branchB = [$this->between->id, $this->acquiredB->id];

    expect(ambsListedIds())->toBe($all)
        ->and(ambsListedIds("&branch_id={$this->branchB->id}"))->toBe($branchB)
        ->and(ambsExportedIds())->toBe($all)
        ->and(ambsExportedIds(['branch_id' => $this->branchB->id]))->toBe($branchB);

    $url = "/api/asset-movements/{$this->insideC->ulid}";
    getJson($url)->assertOk();
    putJson($url, ['moved_at' => '2026-03-05', 'notes' => 'Diperiksa pusat'])->assertOk();
    deleteJson($url)->assertOk();

    postJson('/api/asset-movements', [
        'asset_id' => Asset::factory()->create(['branch_id' => $this->branchC->id])->id,
        'movement_type' => 'transfer',
        'moved_at' => '2026-03-05',
        'to_branch_id' => $this->branchB->id,
        'to_location_id' => AssetLocation::factory()->create(['branch_id' => $this->branchB->id])->id,
    ])->assertCreated();
})->with('pengguna mutasi semua cabang');
