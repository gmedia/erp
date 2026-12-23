<?php

use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('pipeline-dashboard');

/**
 * Status pipeline $document yang sudah 10 hari tidak bergerak, jadi ikut dihitung dan muncul di daftar macet.
 */
function pdcsState(PipelineState $state, Model $document, ?User $lastActor, ?Branch $branch = null): PipelineEntityState
{
    return PipelineEntityState::factory()->create([
        'pipeline_id' => $state->pipeline_id,
        'current_state_id' => $state->id,
        'entity_type' => $document->getMorphClass(),
        'entity_id' => $document->getKey(),
        'branch_id' => $branch?->id,
        'last_transitioned_by' => $lastActor?->id,
        'last_transitioned_at' => now()->subDays(10),
    ]);
}

/**
 * @param  array<string, string>  $headers
 * @return array{total: int, stale: array<int, int>}
 */
function pdcsDashboard(string $query = '', array $headers = []): array
{
    $json = getJson('/api/pipeline-dashboard/data' . $query, $headers)->assertOk()->json();

    return [
        'total' => collect($json['summary'])->sum('count'),
        'stale' => collect($json['stale_entities'])->pluck('id')->sort()->values()->all(),
    ];
}

/**
 * @return array{total: int, stale: array<int, int>}
 */
function pdcsExpected(PipelineEntityState ...$states): array
{
    return ['total' => count($states), 'stale' => collect($states)->pluck('id')->sort()->values()->all()];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['pipeline_dashboard']);
    $this->userB = createCompanyUser($this->companyB, ['pipeline_dashboard']);
    $this->state = PipelineState::factory()->create([
        'pipeline_id' => Pipeline::factory()->create(['is_active' => true])->id,
        'type' => 'intermediate',
    ]);
});

test('ringkasan dan daftar macet mengikuti perusahaan dokumen, bukan orang yang terakhir memindahkannya', function () {
    $documentsOf = fn (Company $company, User $lastActor): array => array_map(
        fn (string $type): PipelineEntityState => pdcsState($this->state, $type::factory()->create(['company_id' => $company->id]), $lastActor),
        array_values(config('pipelines.entity_types')),
    );
    $ofA = $documentsOf($this->companyA, $this->userB);
    $ofB = $documentsOf($this->companyB, $this->userA);

    Sanctum::actingAs($this->userA);
    expect(pdcsDashboard())->toBe(pdcsExpected(...$ofA))
        ->and(pdcsDashboard('?pipeline_id=' . $this->state->pipeline_id))->toBe(pdcsExpected(...$ofA))
        ->and(pdcsDashboard('?entity_type=' . urlencode(Asset::class))['total'])->toBe(1);

    Sanctum::actingAs($this->userB);
    expect(pdcsDashboard())->toBe(pdcsExpected(...$ofB));
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $ofA = pdcsState($this->state, Asset::factory()->create(['company_id' => $this->companyA->id]), $this->userA);
    $ofB = pdcsState($this->state, Asset::factory()->create(['company_id' => $this->companyB->id]), $this->userB);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(createCompanyUser($this->companyA, ['pipeline_dashboard', 'view_all_companies']));
    expect(pdcsDashboard())->toBe(pdcsExpected($ofA))
        ->and(pdcsDashboard(headers: $companyB))->toBe(pdcsExpected($ofB));

    Sanctum::actingAs($this->userA);
    getJson('/api/pipeline-dashboard/data', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('dokumen yang sudah tidak ada mengikuti orang terakhir, tanpa orang milik perusahaan default', function () {
    [$movedByB, $movedBySystem] = PurchaseRequest::factory()->count(2)->create(['company_id' => $this->companyB->id])->all();
    $ofB = pdcsState($this->state, $movedByB, $this->userB);
    $ofDefault = pdcsState($this->state, $movedBySystem, null);
    PurchaseRequest::query()->whereKey([$movedByB->id, $movedBySystem->id])->delete();

    Sanctum::actingAs($this->userA);
    expect(pdcsDashboard())->toBe(pdcsExpected($ofDefault));

    Sanctum::actingAs($this->userB);
    expect(pdcsDashboard())->toBe(pdcsExpected($ofB));
});

test('batas cabang tetap berlaku di dalam perusahaan', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $otherBranchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $own = pdcsState($this->state, Asset::factory()->create(['branch_id' => $branchA->id]), null, $branchA);
    pdcsState($this->state, Asset::factory()->create(['branch_id' => $otherBranchA->id]), null, $otherBranchA);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branchA->id, ['pipeline_dashboard']));
    expect(pdcsDashboard())->toBe(pdcsExpected($own));
});
