<?php

use App\Exports\PurchaseOrderExport;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('branch-isolation', 'purchase-orders');

/**
 * Pengguna ber-cabang (tanpa view_all_branches) bila $branch diberikan; null = tanpa cabang.
 */
function poScopeUser(?Branch $branch, bool $viewAll = false): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $names = ['purchase_order', 'purchase_order.create', 'purchase_order.edit', 'purchase_order.delete'];
    if ($viewAll) {
        $names[] = 'view_all_branches';
    }

    $ids = [];
    foreach ($names as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Gudang milik cabang tertentu; PO dianggap milik cabang gudang tersebut.
 */
function poWarehouseIn(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function poPayload(int $warehouseId): array
{
    return [
        'supplier_id' => Supplier::factory()->create()->id,
        'warehouse_id' => $warehouseId,
        'order_date' => '2026-01-10',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [
            [
                'product_id' => Product::factory()->create()->id,
                'unit_id' => Unit::factory()->create()->id,
                'quantity' => 1,
                'unit_price' => 5000,
                'discount_percent' => 0,
                'tax_percent' => 0,
            ],
        ],
    ];
}

describe('Purchase Order: pengguna cabang tanpa view_all_branches', function () {
    test('index hanya memuat PO cabang sendiri meskipun branch_id cabang lain dikirim', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchA)->id]);
        $otherPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchB)->id]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        $ids = collect(getJson("/api/purchase-orders?branch_id={$branchB->id}")->json('data'))
            ->pluck('id')
            ->all();

        expect($ids)->toContain($ownPo->id)
            ->and($ids)->not->toContain($otherPo->id);
    });

    test('index dengan search tetap dibatasi ke cabang sendiri', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $ownPo = PurchaseOrder::factory()->create([
            'warehouse_id' => poWarehouseIn($branchA)->id,
            'notes' => 'Pesanan Khusus',
        ]);
        $otherPo = PurchaseOrder::factory()->create([
            'warehouse_id' => poWarehouseIn($branchB)->id,
            'notes' => 'Pesanan Khusus',
        ]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        $ids = collect(getJson('/api/purchase-orders?search=Khusus')->json('data'))->pluck('id')->all();

        expect($ids)->toContain($ownPo->id)
            ->and($ids)->not->toContain($otherPo->id);
    });

    test('show PO cabang lain ditolak dengan 404', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchB)->id]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        getJson("/api/purchase-orders/{$otherPo->id}")->assertNotFound();
    });

    test('show PO cabang sendiri berhasil', function () {
        $branchA = Branch::factory()->create();
        $ownPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchA)->id]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        getJson("/api/purchase-orders/{$ownPo->id}")->assertOk();
    });

    test('update PO cabang lain ditolak dengan 404 dan data tidak berubah', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPo = PurchaseOrder::factory()->create([
            'warehouse_id' => poWarehouseIn($branchB)->id,
            'payment_terms' => 'Asal',
        ]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        putJson("/api/purchase-orders/{$otherPo->id}", ['payment_terms' => 'Diubah'])->assertNotFound();

        expect($otherPo->fresh()->payment_terms)->toBe('Asal');
    });

    test('destroy PO cabang lain ditolak dengan 404 dan tidak terhapus', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchB)->id]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        deleteJson("/api/purchase-orders/{$otherPo->id}")->assertNotFound();

        expect(PurchaseOrder::query()->whereKey($otherPo->id)->exists())->toBeTrue();
    });

    test('store dengan gudang cabang lain ditolak', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $warehouseB = poWarehouseIn($branchB);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        postJson('/api/purchase-orders', poPayload($warehouseB->id))->assertForbidden();

        expect(PurchaseOrder::query()->where('warehouse_id', $warehouseB->id)->exists())->toBeFalse();
    });

    test('export hanya memuat PO cabang sendiri meskipun branch_id cabang lain dikirim', function () {
        Excel::fake();
        Storage::fake('public');
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchA)->id]);
        PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchB)->id]);

        Sanctum::actingAs(poScopeUser($branchA), ['*']);

        $response = postJson('/api/purchase-orders/export', ['branch_id' => $branchB->id]);

        $response->assertOk()->assertJsonStructure(['url', 'filename']);

        Excel::assertStored(
            'exports/' . $response->json('filename'),
            'public',
            function (PurchaseOrderExport $export) use ($branchA): bool {
                $branchIds = $export->query()->get()
                    ->map(fn (PurchaseOrder $po): int => $po->warehouse->branch_id)
                    ->unique()
                    ->values()
                    ->all();

                // Harus berisi cabang A (tidak kosong) dan tidak ada cabang lain.
                return $branchIds === [$branchA->id];
            },
        );
    });
});

describe('Purchase Order: pengguna dengan view_all_branches', function () {
    test('melihat PO lintas cabang dan dapat memfilter warehouse cabang tertentu', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $warehouseB = poWarehouseIn($branchB);
        $poA = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchA)->id]);
        $poB = PurchaseOrder::factory()->create(['warehouse_id' => $warehouseB->id]);

        Sanctum::actingAs(poScopeUser(null, viewAll: true), ['*']);

        $all = collect(getJson('/api/purchase-orders')->json('data'))->pluck('id')->all();
        expect($all)->toContain($poA->id, $poB->id);

        $filtered = collect(getJson("/api/purchase-orders?warehouse_id={$warehouseB->id}")->json('data'))
            ->pluck('id')
            ->all();
        expect($filtered)->toContain($poB->id)
            ->and($filtered)->not->toContain($poA->id);
    });

    test('dapat show PO cabang lain', function () {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $otherPo = PurchaseOrder::factory()->create(['warehouse_id' => poWarehouseIn($branchB)->id]);

        Sanctum::actingAs(poScopeUser($branchA, viewAll: true), ['*']);

        getJson("/api/purchase-orders/{$otherPo->id}")->assertOk();
    });
});
