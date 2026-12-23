<?php

use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\IntercompanyTransaction;
use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('entity-state-actions');

/**
 * Alur status satu langkah (draft ke selesai) untuk satu jenis dokumen.
 */
function escsTransition(string $entityType): PipelineTransition
{
    $pipeline = Pipeline::factory()->create(['entity_type' => $entityType, 'is_active' => true]);
    $draft = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'draft', 'type' => 'initial']);
    $done = PipelineState::factory()->create(['pipeline_id' => $pipeline->id, 'code' => 'done', 'type' => 'final']);

    return PipelineTransition::factory()->create([
        'pipeline_id' => $pipeline->id,
        'from_state_id' => $draft->id,
        'to_state_id' => $done->id,
        'required_permission' => null,
        'requires_comment' => false,
        'guard_conditions' => null,
    ]);
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->transition = escsTransition(Asset::class);
    $this->assetA = Asset::factory()->create(['branch_id' => $this->branchA->id]);
    $this->assetB = Asset::factory()->create(['branch_id' => $this->branchB->id]);

    foreach ([$this->assetA, $this->assetB] as $asset) {
        PipelineEntityState::query()->updateOrCreate(
            ['entity_type' => Asset::class, 'entity_id' => $asset->id],
            ['pipeline_id' => $this->transition->pipeline_id, 'current_state_id' => $this->transition->from_state_id],
        );
        ApprovalRequest::factory()->create(['approvable_type' => Asset::class, 'approvable_id' => $asset->id]);
    }
});

test('status dokumen perusahaan lain tidak bisa dibaca atau diubah', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['pipeline', 'view_all_branches']));

    foreach ([$this->assetB->ulid, (string) $this->assetB->id] as $key) {
        $responses = [
            getJson("/api/entity-states/asset/{$key}"),
            getJson("/api/entity-states/asset/{$key}/timeline"),
            getJson("/api/entity-states/asset/{$key}/approvals"),
            postJson("/api/entity-states/asset/{$key}/transition", ['transition_id' => $this->transition->id]),
        ];

        foreach ($responses as $response) {
            $response->assertNotFound()->assertJsonPath('error_code', 'entity_state.entity_not_found');
        }
    }

    expect($this->assetB->pipelineEntityState()->first()->current_state_id)->toBe($this->transition->from_state_id);
});

test('status dokumen perusahaan aktif tetap bisa dibaca dan diubah', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['pipeline', 'view_all_branches']));

    getJson("/api/entity-states/asset/{$this->assetA->ulid}")->assertOk();
    getJson("/api/entity-states/asset/{$this->assetA->ulid}/timeline")->assertOk();
    getJson("/api/entity-states/asset/{$this->assetA->ulid}/approvals")->assertOk()->assertJsonCount(1, 'data');
    postJson("/api/entity-states/asset/{$this->assetA->ulid}/transition", ['transition_id' => $this->transition->id])
        ->assertOk();

    expect($this->assetA->pipelineEntityState()->first()->current_state_id)->toBe($this->transition->to_state_id);
});

test('pemegang view_all_companies memakai perusahaan yang dipilih', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['pipeline', 'view_all_branches', 'view_all_companies']));
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    getJson("/api/entity-states/asset/{$this->assetB->ulid}", $headers)->assertOk();
    getJson("/api/entity-states/asset/{$this->assetA->ulid}", $headers)->assertNotFound();
});

test('pengguna satu cabang tidak bisa mengubah status aset cabang lain', function () {
    $otherBranch = Branch::factory()->create(['company_id' => $this->companyA->id]);
    Sanctum::actingAs(CreatesBranchScopedUser::make($otherBranch->id, ['pipeline']));

    postJson("/api/entity-states/asset/{$this->assetA->ulid}/transition", ['transition_id' => $this->transition->id])
        ->assertNotFound();
    expect($this->assetA->pipelineEntityState()->first()->current_state_id)->toBe($this->transition->from_state_id);

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, ['pipeline']));
    getJson("/api/entity-states/asset/{$this->assetA->ulid}")->assertOk();
});

test('permintaan pembelian mengikuti halamannya: hanya cabang pengguna', function () {
    $requestA = PurchaseRequest::factory()->create(['branch_id' => $this->branchA->id]);
    $requestB = PurchaseRequest::factory()->create(['branch_id' => $this->branchB->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $this->companyA->id]);

    foreach ([
        [CreatesBranchScopedUser::make($this->branchA->id, ['pipeline']), 200],
        [CreatesBranchScopedUser::make($otherBranch->id, ['pipeline']), 404],
        [CreatesBranchScopedUser::make($otherBranch->id, ['pipeline', 'view_all_branches']), 200],
        [createCompanyUser($this->companyA, ['pipeline']), 200],
    ] as [$user, $status]) {
        Sanctum::actingAs($user);
        getJson("/api/entity-states/purchase_request/{$requestA->ulid}/approvals")->assertStatus($status);
        getJson("/api/entity-states/purchase_request/{$requestB->ulid}/approvals")->assertNotFound();
    }
});

test('riwayat transaksi antar perusahaan hanya terlihat oleh kedua pihak', function () {
    $third = Company::factory()->create();
    $currency = Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
    );
    $transaction = IntercompanyTransaction::query()->create([
        'transaction_number' => 'IC-2026-00001',
        'source_company_id' => $this->companyA->id,
        'source_branch_id' => $this->branchA->id,
        'target_company_id' => $this->companyB->id,
        'target_branch_id' => $this->branchB->id,
        'transaction_type' => IntercompanyTransaction::TYPE_SALE,
        'transaction_date' => '2026-06-15',
        'currency_id' => $currency->id,
        'amount' => '1500000.00',
    ]);
    $path = "/api/entity-states/intercompany_transaction/{$transaction->ulid}/approvals";

    foreach ([[$this->companyA, 200], [$this->companyB, 200], [$third, 404]] as [$company, $status]) {
        Sanctum::actingAs(createCompanyUser($company, ['pipeline', 'view_all_branches']));
        getJson($path)->assertStatus($status);
    }
});
