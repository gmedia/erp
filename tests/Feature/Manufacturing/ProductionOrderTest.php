<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Domain\Branch\BranchResolverRegistry;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Exceptions\ApiErrorException;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorProductionOrderApprovalStatus;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\SalesOrder;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\DocumentNumberResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const PRODUCTION_ORDER_MIGRATION = '2026_12_30_000044_extend_production_orders_tables';

const PRODUCTION_ORDER_PERMISSIONS = [
    'production_order', 'production_order.create', 'production_order.edit', 'production_order.delete',
    'production_order.release', 'production_order.approve',
];

function productionOrderActor(array $extra = [], ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions([...PRODUCTION_ORDER_PERMISSIONS, ...$extra]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $user->employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }

    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Produk jadi dengan BOM aktif satu komponen (kuantitas 2 per unit, waste 10%).
 *
 * @return array{finished: Product, material: Product, version: BomVersion}
 */
function productionOrderBom(?Branch $branch = null): array
{
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $material = Product::factory()->create(['type' => 'raw_material', 'cost' => '100.00']);
    $header = BomHeader::factory()->create(['finished_product_id' => $finished->id, 'branch_id' => $branch?->id, 'company_id' => $branch?->company_id]);
    $version = BomVersion::factory()->create(['bom_header_id' => $header->id, 'version_number' => 1, 'status' => 'active', 'standard_batch_size' => '1']);
    BillOfMaterial::factory()->create([
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '2',
        'waste_percentage' => '10',
        'unit_id' => $material->unit_id,
    ]);

    return ['finished' => $finished, 'material' => $material, 'version' => $version];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function productionOrderPayload(Product $finished, Branch $branch, array $extra = []): array
{
    return [
        'product_id' => $finished->id,
        'branch_id' => $branch->id,
        'quantity' => '10',
        'planned_start_date' => '2026-12-31',
        ...$extra,
    ];
}

function productionOrderDraft(User $creator, ?Branch $branch = null, array $overrides = []): ProductionOrder
{
    $branch ??= Branch::factory()->create();
    $bom = productionOrderBom();
    $order = ProductionOrder::factory()->create([
        'product_id' => $bom['finished']->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => 'draft',
        'created_by' => $creator->id,
        'actual_start_date' => null,
        'actual_end_date' => null,
        'total_cost' => 0,
        ...$overrides,
    ]);
    ProductionOrderItem::factory()->create(['production_order_id' => $order->id, 'product_id' => $bom['material']->id]);

    return $order;
}

function productionOrderApproval(ProductionOrder $order, User $submitter, User $approver): ApprovalRequest
{
    $flow = ApprovalFlow::factory()->create(['approvable_type' => ProductionOrder::class]);
    $flowStep = ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $flow->id,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);
    $request = ApprovalRequest::factory()->create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => ProductionOrder::class,
        'approvable_id' => $order->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
        'branch_id' => $order->branch_id,
    ]);
    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return $request;
}

function productionOrderFlow(User $approver): ApprovalFlow
{
    $flow = ApprovalFlow::factory()->create(['approvable_type' => ProductionOrder::class, 'is_active' => true, 'conditions' => null]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    return $flow;
}

describe('CRUD, nomor PRD, dan ledakan BOM', function () {
    test('POST membuat draft PRD-YYYY-000001 dari BOM aktif dengan snapshot waste BCMath', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $bom = productionOrderBom();

        $response = postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, ['source_warehouse_id' => $warehouse->id]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.order_number', 'PRD-2026-000001')
            ->assertJsonPath('data.bom_version_id', $bom['version']->id)
            ->assertJsonPath('data.items.0.product_id', $bom['material']->id)
            ->assertJsonPath('data.items.0.quantity_planned', '22.0000')
            ->assertJsonPath('data.items.0.waste_percentage', '10.00')
            ->assertJsonPath('data.items.0.warehouse_id', $warehouse->id);

        expect($response->json('data.ulid'))->toHaveLength(26)
            ->and($response->json('data.id'))->toBeInt();

        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch))
            ->assertCreated()
            ->assertJsonPath('data.order_number', 'PRD-2026-000002');

        $this->assertDatabaseHas('production_orders', ['ulid' => $response->json('data.ulid'), 'company_id' => $branch->company_id]);
    });

    test('cabang baru dari POST /api/branches tanpa company_id otomatis ikut perusahaan aktif dan bisa dipakai PRD', function () {
        productionOrderActor(['branch', 'branch.create']);
        $bom = productionOrderBom();

        $created = postJson('/api/branches', ['name' => 'Cabang Produksi Baru'])
            ->assertCreated()
            ->assertJsonPath('data.company_id', Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'));

        expect($created->json('data.company_id'))->not->toBeNull();

        $branch = Branch::query()->findOrFail($created->json('data.id'));

        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');
    });

    test('POST tanpa BOM aktif dan tanpa item manual ditolak 422', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $finished = Product::factory()->create(['type' => 'finished_good']);

        postJson('/api/production-orders', productionOrderPayload($finished, $branch))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'manufacturing.production_order_no_bom');
    });

    test('POST dengan item manual mengabaikan ledakan BOM dan PUT draft menyinkronkan item', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $finished = Product::factory()->create(['type' => 'finished_good']);
        $materialA = Product::factory()->create(['type' => 'raw_material']);
        $materialB = Product::factory()->create(['type' => 'raw_material']);

        $created = postJson('/api/production-orders', productionOrderPayload($finished, $branch, [
            'items' => [['product_id' => $materialA->id, 'quantity_planned' => '5.5', 'waste_percentage' => '2.5']],
        ]))->assertCreated()->assertJsonCount(1, 'data.items');

        $ulid = $created->json('data.ulid');

        putJson("/api/production-orders/{$ulid}", [
            'notes' => 'Revisi',
            'items' => [
                ['product_id' => $materialA->id, 'quantity_planned' => '1'],
                ['product_id' => $materialB->id, 'quantity_planned' => '2.25'],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.items')->assertJsonPath('data.notes', 'Revisi');

        expect(ProductionOrderItem::query()->where('production_order_id', $created->json('data.id'))->count())->toBe(2);
    });

    test('PUT mengubah kuantitas menghitung ulang ledakan BOM', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $bom = productionOrderBom();

        $ulid = postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch))->assertCreated()->json('data.ulid');

        putJson("/api/production-orders/{$ulid}", ['quantity' => '20'])
            ->assertOk()
            ->assertJsonPath('data.items.0.quantity_planned', '44.0000');
    });

    test('GET index dan show memakai ULID dengan filter dan pencarian', function () {
        $branch = Branch::factory()->create();
        $user = productionOrderActor();
        $order = productionOrderDraft($user, $branch);
        productionOrderDraft($user, $branch, ['status' => 'cancelled']);

        getJson('/api/production-orders?status=draft&branch_id=' . $branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $order->ulid);

        getJson('/api/production-orders?search=' . $order->order_number)->assertOk()->assertJsonCount(1, 'data');
        getJson("/api/production-orders/{$order->ulid}")->assertOk()->assertJsonPath('data.id', $order->id);
        getJson('/api/production-orders?status=bukan-status')->assertStatus(422);
    });

    test('DELETE hanya untuk draft yang belum diajukan', function () {
        $user = productionOrderActor();
        $draft = productionOrderDraft($user);
        $released = productionOrderDraft($user, null, ['status' => 'released']);
        $submitted = productionOrderDraft($user, null, ['submitted_at' => now(), 'submitted_by' => $user->id]);

        deleteJson("/api/production-orders/{$released->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_draft');
        deleteJson("/api/production-orders/{$submitted->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_submitted_locked');
        deleteJson("/api/production-orders/{$draft->ulid}")->assertNoContent();
        $this->assertDatabaseMissing('production_orders', ['id' => $draft->id]);
    });

    test('validasi ketat: notasi ilmiah, array, dan nilai di luar batas tanpa HTTP 500', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $bom = productionOrderBom();
        $payload = productionOrderPayload($bom['finished'], $branch);

        postJson('/api/production-orders', [...$payload, 'quantity' => '1e5'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        postJson('/api/production-orders', [...$payload, 'quantity' => '0'])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'quantity' => ['1']])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'product_id' => [1]])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'source_warehouse_id' => [1]])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'planned_start_date' => '31-12-2026'])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'planned_end_date' => '2026-12-30'])->assertStatus(422)->assertJsonValidationErrors('planned_end_date');
        postJson('/api/production-orders', [...$payload, 'items' => [['product_id' => $bom['material']->id, 'quantity_planned' => '1e2']]])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'items' => [['product_id' => $bom['material']->id, 'quantity_planned' => '1', 'waste_percentage' => '100.01']]])->assertStatus(422);
        postJson('/api/production-orders', [...$payload, 'items' => 'x'])->assertStatus(422);
    });

    test('tanpa izin menghasilkan 403 dan ULID tak dikenal 404', function () {
        $branch = Branch::factory()->create();
        $bom = productionOrderBom();
        $order = productionOrderDraft(User::factory()->create());

        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        getJson('/api/production-orders')->assertForbidden();

        Sanctum::actingAs(createTestUserWithPermissions(['production_order']), ['*']);
        getJson('/api/production-orders')->assertOk();
        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch))->assertForbidden();
        putJson("/api/production-orders/{$order->ulid}", ['notes' => 'x'])->assertForbidden();
        deleteJson("/api/production-orders/{$order->ulid}")->assertForbidden();
        postJson("/api/production-orders/{$order->ulid}/release")->assertForbidden();

        getJson('/api/production-orders/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    });
});

describe('Cakupan cabang dan relasi', function () {
    test('order cabang lain 404 pada semua aksi dan tersembunyi dari index', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $user = productionOrderActor(branch: $branchA);
        $own = productionOrderDraft($user, $branchA);
        $foreign = productionOrderDraft($user, $branchB);

        getJson("/api/production-orders/{$foreign->ulid}")->assertNotFound();
        putJson("/api/production-orders/{$foreign->ulid}", ['quantity' => 'bukan-angka'])->assertNotFound();
        deleteJson("/api/production-orders/{$foreign->ulid}")->assertNotFound();
        postJson("/api/production-orders/{$foreign->ulid}/submit")->assertNotFound();
        postJson("/api/production-orders/{$foreign->ulid}/release")->assertNotFound();
        postJson("/api/production-orders/{$foreign->ulid}/cancel")->assertNotFound();

        $ids = collect(getJson('/api/production-orders?branch_id=' . $branchB->id)->assertOk()->json('data'))->pluck('ulid')->all();
        expect($ids)->toContain($own->ulid)->not->toContain($foreign->ulid);
    });

    test('POST ke cabang lain 403; gudang dan SO dari cabang lain 422', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        productionOrderActor(branch: $branchA);
        $bom = productionOrderBom();
        $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $branchB->id]);
        $foreignSalesOrder = SalesOrder::factory()->create(['branch_id' => $branchB->id]);

        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchB))->assertForbidden();
        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchA, ['sales_order_id' => $foreignSalesOrder->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('sales_order_id');

        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchA, ['source_warehouse_id' => $foreignWarehouse->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('source_warehouse_id');
        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchA, ['target_warehouse_id' => $foreignWarehouse->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_warehouse_id');
    });

    test('versi BOM milik produk lain atau tidak aktif ditolak 422', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $bom = productionOrderBom();
        $other = productionOrderBom();
        $draftVersion = BomVersion::factory()->create(['bom_header_id' => $bom['version']->bom_header_id, 'version_number' => 2, 'status' => 'draft']);

        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, ['bom_version_id' => $other['version']->id]))
            ->assertStatus(422)->assertJsonValidationErrors('bom_version_id');
        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, ['bom_version_id' => $draftVersion->id]))
            ->assertStatus(422)->assertJsonValidationErrors('bom_version_id');
        postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, ['bom_version_id' => $bom['version']->id]))
            ->assertCreated();
    });

    test('product_lot_id harus milik produk baris dan cabang yang sama (422 bila tidak cocok)', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $finished = Product::factory()->create(['type' => 'finished_good']);
        $material = Product::factory()->create(['type' => 'raw_material']);
        $otherProduct = Product::factory()->create(['type' => 'raw_material']);
        $goodLot = ProductLot::factory()->create(['product_id' => $material->id, 'branch_id' => $branch->id]);
        $wrongProductLot = ProductLot::factory()->create(['product_id' => $otherProduct->id, 'branch_id' => $branch->id]);
        $wrongBranchLot = ProductLot::factory()->create(['product_id' => $material->id]);

        $line = fn (int $lotId): array => ['items' => [['product_id' => $material->id, 'quantity_planned' => '3', 'product_lot_id' => $lotId]]];

        postJson('/api/production-orders', productionOrderPayload($finished, $branch, $line($wrongProductLot->id)))
            ->assertStatus(422)->assertJsonValidationErrors('items.0.product_lot_id');
        postJson('/api/production-orders', productionOrderPayload($finished, $branch, $line($wrongBranchLot->id)))
            ->assertStatus(422)->assertJsonValidationErrors('items.0.product_lot_id');
        postJson('/api/production-orders', productionOrderPayload($finished, $branch, $line($goodLot->id)))
            ->assertCreated()->assertJsonPath('data.items.0.product_lot_id', $goodLot->id);
    });

    test('BOM cabang lain, perusahaan lain, atau header nonaktif ditolak 422 pada POST dan PUT', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $user = productionOrderActor();

        $foreignBranchBom = productionOrderBom($branchB);
        $inactiveBom = productionOrderBom();
        BomHeader::query()->whereKey($inactiveBom['version']->bom_header_id)->update(['is_active' => false]);
        $foreignCompanyBom = productionOrderBom();
        BomHeader::query()->whereKey($foreignCompanyBom['version']->bom_header_id)->update(['company_id' => Company::factory()->create()->id]);
        $ownBom = productionOrderBom($branchA);

        foreach ([$foreignBranchBom, $inactiveBom, $foreignCompanyBom] as $bom) {
            postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchA, ['bom_version_id' => $bom['version']->id]))
                ->assertStatus(422)->assertJsonValidationErrors('bom_version_id');
            postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branchA))
                ->assertStatus(422);
        }

        $created = postJson('/api/production-orders', productionOrderPayload($ownBom['finished'], $branchA, ['bom_version_id' => $ownBom['version']->id]))
            ->assertCreated();

        $order = ProductionOrder::query()->findOrFail($created->json('data.id'));
        $order->update(['product_id' => $foreignBranchBom['finished']->id]);
        putJson("/api/production-orders/{$order->ulid}", ['bom_version_id' => $foreignBranchBom['version']->id])
            ->assertStatus(422)->assertJsonValidationErrors('bom_version_id');
        expect($user->id)->toBeInt();
    });

    test('DELETE mengunci baris order di dalam transaksi (anti-race submit/release)', function () {
        $user = productionOrderActor();
        $draft = productionOrderDraft($user);
        $locks = [];

        DB::listen(function ($query) use (&$locks): void {
            if (str_contains(strtolower($query->sql), 'for update') && str_contains($query->sql, 'production_orders')) {
                $locks[] = DB::transactionLevel();
            }
        });

        deleteJson("/api/production-orders/{$draft->ulid}")->assertNoContent();

        expect($locks)->not->toBeEmpty()->and(min($locks))->toBeGreaterThan(0);
    });

    test('PUT kuantitas "10" vs "10.00" tidak meledakkan ulang BOM dan mempertahankan override item', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $bom = productionOrderBom();
        $lot = ProductLot::factory()->create(['product_id' => $bom['material']->id, 'branch_id' => $branch->id]);

        $ulid = postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, [
            'quantity' => '10.00',
            'bom_version_id' => $bom['version']->id,
            'items' => [['product_id' => $bom['material']->id, 'quantity_planned' => '3', 'product_lot_id' => $lot->id, 'notes' => 'Override lot']],
        ]))->assertCreated()->json('data.ulid');

        putJson("/api/production-orders/{$ulid}", ['quantity' => '10', 'bom_version_id' => (string) $bom['version']->id, 'notes' => 'Revisi'])
            ->assertOk()
            ->assertJsonPath('data.items.0.product_lot_id', $lot->id)
            ->assertJsonPath('data.items.0.notes', 'Override lot')
            ->assertJsonPath('data.items.0.quantity_planned', '3.0000');
    });

    test('PUT planned_end_date null mengosongkan tanggal selesai tanpa gagal validasi rentang', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $bom = productionOrderBom();

        $ulid = postJson('/api/production-orders', productionOrderPayload($bom['finished'], $branch, ['planned_end_date' => '2027-01-15']))
            ->assertCreated()->json('data.ulid');

        putJson("/api/production-orders/{$ulid}", ['planned_end_date' => null])
            ->assertOk()
            ->assertJsonPath('data.planned_end_date', null);

        putJson("/api/production-orders/{$ulid}", ['planned_end_date' => '2026-12-01'])
            ->assertStatus(422)->assertJsonValidationErrors('planned_end_date');
    });

    test('product_lot_id harus berada di gudang efektif baris', function () {
        $branch = Branch::factory()->create();
        productionOrderActor();
        $finished = Product::factory()->create(['type' => 'finished_good']);
        $material = Product::factory()->create(['type' => 'raw_material']);
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $otherWarehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $lot = ProductLot::factory()->create(['product_id' => $material->id, 'branch_id' => $branch->id, 'warehouse_id' => $otherWarehouse->id]);

        postJson('/api/production-orders', productionOrderPayload($finished, $branch, [
            'source_warehouse_id' => $warehouse->id,
            'items' => [['product_id' => $material->id, 'quantity_planned' => '3', 'product_lot_id' => $lot->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('items.0.product_lot_id');

        postJson('/api/production-orders', productionOrderPayload($finished, $branch, [
            'source_warehouse_id' => $warehouse->id,
            'items' => [['product_id' => $material->id, 'quantity_planned' => '3', 'product_lot_id' => $lot->id, 'warehouse_id' => $otherWarehouse->id]],
        ]))->assertCreated();
    });
});

describe('Workflow rilis, ApprovalFlow, dan SoD', function () {
    test('rilis langsung tanpa alur: pembuat ditolak 403, pengguna lain berhasil', function () {
        $creator = productionOrderActor();
        $order = productionOrderDraft($creator);

        postJson("/api/production-orders/{$order->ulid}/release")
            ->assertForbidden()->assertJsonPath('error_code', 'approval.self_approval_forbidden');
        expect($order->fresh()->status)->toBe('draft');

        $other = productionOrderActor();
        postJson("/api/production-orders/{$order->ulid}/release")
            ->assertOk()
            ->assertJsonPath('data.status', 'released')
            ->assertJsonPath('data.approved_by', $other->id)
            ->assertJsonPath('data.released_by', $other->id);

        postJson("/api/production-orders/{$order->ulid}/release")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_draft');
    });

    test('rilis langsung: pengaju (submitted_by) ditolak walau bukan pembuat', function () {
        $creator = User::factory()->create();
        $order = productionOrderDraft($creator);

        $submitter = productionOrderActor();
        postJson("/api/production-orders/{$order->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'draft');
        expect($order->fresh()->submitted_by)->toBe($submitter->id);

        postJson("/api/production-orders/{$order->ulid}/release")->assertForbidden();

        productionOrderActor();
        postJson("/api/production-orders/{$order->ulid}/release")->assertOk()->assertJsonPath('data.status', 'released');
    });

    test('forbidsSelfApprovalUserIds berisi submitted_by dan created_by tanpa duplikat dan null', function () {
        $user = User::factory()->create();
        $order = new ProductionOrder(['created_by' => $user->id, 'submitted_by' => $user->id]);
        $both = new ProductionOrder(['created_by' => 7, 'submitted_by' => 9]);

        expect($order->forbidsSelfApprovalUserIds())->toBe([$user->id])
            ->and($both->forbidsSelfApprovalUserIds())->toEqualCanonicalizing([7, 9])
            ->and((new ProductionOrder)->forbidsSelfApprovalUserIds())->toBe([]);
    });

    test('dengan ApprovalFlow aktif: submit membuat request, rilis langsung diblokir, persetujuan final merilis', function () {
        $creator = productionOrderActor();
        $approver = User::factory()->create();
        productionOrderFlow($approver);
        $order = productionOrderDraft($creator);

        postJson("/api/production-orders/{$order->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'draft');

        $request = ApprovalRequest::query()->where('approvable_type', ProductionOrder::class)->where('approvable_id', $order->id)->sole();
        expect($request->status)->toBe('pending')->and($request->branch_id)->toBe($order->branch_id);

        postJson("/api/production-orders/{$order->ulid}/release")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_pending_approval');
        putJson("/api/production-orders/{$order->ulid}", ['notes' => 'x'])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_submitted_locked');

        app(ApproveApprovalRequestAction::class)->execute($request, $request->steps()->firstOrFail(), $approver->id, null);

        $fresh = $order->fresh();
        expect($fresh->status)->toBe('released')
            ->and($fresh->approved_by)->toBe($approver->id)
            ->and($fresh->released_by)->toBe($approver->id)
            ->and($fresh->released_at)->not->toBeNull();
    });

    test('dengan ApprovalFlow aktif tanpa request: rilis langsung 422 approval_required', function () {
        $creator = productionOrderActor();
        productionOrderFlow(User::factory()->create());
        $order = productionOrderDraft($creator);
        productionOrderActor();

        postJson("/api/production-orders/{$order->ulid}/release")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_approval_required');
    });

    test('SoD end-to-end: pembuat/pengaju ditolak menyetujui dan tidak muncul di inbox, approver lain muncul', function () {
        $creator = User::factory()->create();
        $submitter = User::factory()->create();
        $approver = User::factory()->create();
        $order = productionOrderDraft($creator, null, ['submitted_by' => $submitter->id, 'submitted_at' => now()]);

        // Pembuat memegang step approver (kasus self-approval); pengaju dan approver lain juga memegang step terpisah.
        foreach ([$creator, $submitter, $approver] as $holder) {
            $request = productionOrderApproval($order, $submitter, $holder);
            $step = $request->steps()->firstOrFail();

            if ($holder->is($approver)) {
                continue;
            }

            try {
                app(ApproveApprovalRequestAction::class)->execute($request, $step, $holder->id, null);
                $this->fail('Persetujuan sendiri harus ditolak.');
            } catch (ApiErrorException $e) {
                expect($e->getStatusCode())->toBe(403)->and($e->errorCode)->toBe('approval.self_approval_forbidden');
            }

            expect($step->fresh()->status)->toBe('pending');
        }

        expect($order->fresh()->status)->toBe('draft');

        $inbox = fn (User $user): array => ApprovalRequestStep::query()->pendingInboxForUser($user->id)->pluck('approval_request_id')->all();

        expect($inbox($creator))->toBe([])
            ->and($inbox($submitter))->toBe([])
            ->and($inbox($approver))->toHaveCount(1);
    });

    test('penolakan melepas kunci pengajuan dan order tetap draft; order cancelled tidak dibangkitkan', function () {
        $creator = User::factory()->create();
        $approver = User::factory()->create();
        $order = productionOrderDraft($creator, null, ['submitted_by' => $creator->id, 'submitted_at' => now()]);
        $request = productionOrderApproval($order, $creator, $approver);

        app(MirrorProductionOrderApprovalStatus::class)->handle(new ApprovalRequestRejected($request, $approver->id, 'Stok tidak cukup'));

        $fresh = $order->fresh();
        expect($fresh->status)->toBe('draft')->and($fresh->submitted_at)->toBeNull()->and($fresh->submitted_by)->toBeNull();

        $cancelled = productionOrderDraft($creator, null, ['status' => 'cancelled']);
        $cancelledRequest = productionOrderApproval($cancelled, $creator, $approver);
        app(MirrorProductionOrderApprovalStatus::class)->handle(new ApprovalRequestApproved($cancelledRequest, $approver->id, true));

        expect($cancelled->fresh()->status)->toBe('cancelled');

        $intermediate = productionOrderDraft($creator);
        app(MirrorProductionOrderApprovalStatus::class)->handle(new ApprovalRequestApproved(productionOrderApproval($intermediate, $creator, $approver), $approver->id, false));

        expect($intermediate->fresh()->status)->toBe('draft');
    });

    test('cancel dari draft dan released membatalkan approval request aktif; status lain 422', function () {
        $user = productionOrderActor();
        $approver = User::factory()->create();

        $draft = productionOrderDraft($user);
        $request = productionOrderApproval($draft, $user, $approver);

        postJson("/api/production-orders/{$draft->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect($request->fresh()->status)->toBe('cancelled')
            ->and($request->steps()->first()->status)->toBe('skipped');

        $released = productionOrderDraft($user, null, ['status' => 'released']);
        postJson("/api/production-orders/{$released->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        foreach (['in_progress', 'completed', 'cancelled'] as $status) {
            $order = productionOrderDraft($user, null, ['status' => $status]);
            postJson("/api/production-orders/{$order->ulid}/cancel")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_cancellable');
        }
    });

    test('submit tanpa item ditolak 422', function () {
        $user = productionOrderActor();
        $order = productionOrderDraft($user);
        $order->items()->delete();

        postJson("/api/production-orders/{$order->ulid}/submit")->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_no_items');
    });
});

describe('Lima registri ApprovalFlow', function () {
    test('BranchResolverRegistry, DocumentNumberResolver, notifikasi ULID, dan riwayat approval terdaftar', function () {
        $order = productionOrderDraft(User::factory()->create());

        expect(app(BranchResolverRegistry::class)->isRegistered(ProductionOrder::class))->toBeTrue()
            ->and(app(BranchResolverRegistry::class)->resolve($order))->toBe($order->branch_id)
            ->and(app(DocumentNumberResolver::class)->resolve(ProductionOrder::class, $order->id))->toBe($order->order_number);

        $request = productionOrderApproval($order, User::factory()->create(), User::factory()->create());
        $method = new ReflectionMethod(DispatchGenericNotification::class, 'targetUrlFor');
        $url = $method->invoke(app(DispatchGenericNotification::class), $request);

        expect($url)->toBe("/manufacturing/production-orders/{$order->ulid}")
            ->and($url)->not->toContain("/{$order->id}");

        foreach ([ApprovalRequestApproved::class, ApprovalRequestRejected::class] as $event) {
            $registered = collect(Event::getListeners($event))
                ->map(fn (Closure $listener): mixed => (new ReflectionFunction($listener))->getStaticVariables()['listener'] ?? null)
                ->filter(fn (mixed $listener): bool => $listener === MirrorProductionOrderApprovalStatus::class)
                ->count();

            expect($registered)->toBe(1);
        }

        Sanctum::actingAs(createTestUserWithPermissions(['production_order']), ['*']);
        getJson("/api/entity-states/production_order/{$order->ulid}/approvals")->assertOk();
    });
});

describe('Migrasi 000044', function () {
    test('up/down: ulid backfill, kolom, FK dilepas sebelum kolom, enum status, lalu up ulang', function () {
        $migration = require database_path('migrations/' . PRODUCTION_ORDER_MIGRATION . '.php');

        expect(Schema::hasColumns('production_orders', ['ulid', 'company_id', 'bom_version_id', 'source_warehouse_id', 'target_warehouse_id', 'department_id', 'sales_order_id', 'quantity_completed', 'quantity_scrapped', 'material_cost', 'overhead_cost', 'variance_cost', 'wip_journal_entry_id', 'completion_journal_entry_id', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'released_by', 'released_at']))->toBeTrue()
            ->and(Schema::hasColumns('production_order_items', ['warehouse_id', 'product_lot_id', 'stock_movement_id', 'waste_percentage']))->toBeTrue();

        try {
            $order = productionOrderDraft(User::factory()->create(), null, ['status' => 'released']);
            $legacyUlid = $order->ulid;

            $migration->down();

            expect(Schema::hasColumn('production_orders', 'ulid'))->toBeFalse()
                ->and(Schema::hasColumn('production_orders', 'bom_version_id'))->toBeFalse()
                ->and(Schema::hasColumn('production_order_items', 'product_lot_id'))->toBeFalse()
                ->and(DB::table('production_orders')->where('id', $order->id)->value('status'))->toBe('draft');

            // up() ulang mem-backfill ULID untuk baris lama dan tidak menjatuhkan data.
            $migration->up();

            $ulid = DB::table('production_orders')->where('id', $order->id)->value('ulid');
            expect($ulid)->toHaveLength(26)
                ->and($ulid)->not->toBe($legacyUlid)
                ->and(Schema::hasIndex('production_orders', 'production_orders_ulid_unique'))->toBeTrue()
                ->and(DB::table('production_order_items')->where('production_order_id', $order->id)->count())->toBe(1);
        } finally {
            if (! Schema::hasColumn('production_orders', 'ulid')) {
                $migration->up();
            }

            RefreshDatabaseState::$migrated = false;
        }
    });

    test('up() idempoten: dijalankan dua kali tidak error', function () {
        $migration = require database_path('migrations/' . PRODUCTION_ORDER_MIGRATION . '.php');

        try {
            $migration->up();
            expect(Schema::hasColumn('production_orders', 'ulid'))->toBeTrue();
        } finally {
            RefreshDatabaseState::$migrated = false;
        }
    });
});

test('Unit milik item manual terisi dari produk bila tidak dikirim', function () {
    $branch = Branch::factory()->create();
    productionOrderActor();
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $unit = Unit::factory()->create();
    $material = Product::factory()->create(['type' => 'raw_material', 'unit_id' => $unit->id]);

    postJson('/api/production-orders', productionOrderPayload($finished, $branch, [
        'items' => [['product_id' => $material->id, 'quantity_planned' => '1']],
    ]))->assertCreated()->assertJsonPath('data.items.0.unit_id', $unit->id);
});

test('factory menurunkan tanggal aktual dan total biaya dari status akhir', function () {
    $overrides = ['product_id' => 1, 'unit_id' => 1, 'created_by' => null];

    // Status bawaan factory acak, jadi diulang agar setiap kemungkinan status ikut teruji.
    foreach (range(1, 10) as $_) {
        $draft = ProductionOrder::factory()->make([...$overrides, 'status' => 'draft']);
        expect($draft->actual_start_date)->toBeNull()
            ->and($draft->actual_end_date)->toBeNull()
            ->and((float) $draft->total_cost)->toBe(0.0);

        foreach ([
            ProductionOrder::factory()->make([...$overrides, 'status' => 'in_progress']),
            ProductionOrder::factory()->inProgress()->make($overrides),
        ] as $inProgress) {
            expect($inProgress->actual_start_date)->not->toBeNull()
                ->and($inProgress->actual_end_date)->toBeNull()
                ->and((float) $inProgress->total_cost)->toBe(0.0);
        }

        $completed = ProductionOrder::factory()->make([...$overrides, 'status' => 'completed']);
        expect($completed->actual_start_date)->not->toBeNull()
            ->and($completed->actual_end_date?->gte($completed->actual_start_date))->toBeTrue()
            ->and((float) $completed->total_cost)->toBeGreaterThan(0.0);
    }
});
