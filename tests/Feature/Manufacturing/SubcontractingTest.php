<?php

use App\Models\BillOfMaterial;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const SUBCONTRACT_PERMISSIONS = [
    'subcontract_order',
    'subcontract_order.create',
    'subcontract_order.edit',
    'subcontract_order.delete',
    'subcontract_component_issue',
];

/**
 * Dunia uji subkontrak: perusahaan, cabang, aktor ber-izin, supplier, produk, BOM, dan gudang.
 *
 * @return array<string, mixed>
 */
function subcontractWorld(array $extraPermissions = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    $user = createTestUserWithPermissions([...SUBCONTRACT_PERMISSIONS, ...$extraPermissions]);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    $finished = Product::factory()->create(['type' => 'finished_good', 'branch_id' => $branch->id]);
    $material = Product::factory()->create([
        'type' => 'raw_material',
        'branch_id' => $branch->id,
        'tracking_mode' => Product::TRACKING_NONE,
        'cost' => '10.0000',
    ]);

    $bom = BillOfMaterial::factory()->create([
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'unit_id' => $material->unit_id,
        'quantity' => '2.0000',
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'user' => $user,
        'supplier' => Supplier::factory()->create(['branch_id' => $branch->id]),
        'finished' => $finished,
        'material' => $material,
        'bom' => $bom,
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function subcontractPayload(array $world, array $overrides = []): array
{
    return [
        'supplier_id' => $world['supplier']->id,
        'bill_of_material_id' => $world['bom']->id,
        'branch_id' => $world['branch']->id,
        'due_date' => now()->addDays(7)->toDateString(),
        'items' => [
            [
                'product_id' => $world['finished']->id,
                'quantity_sent' => '10.0000',
                'unit_cost' => '25.5000',
            ],
        ],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 */
function subcontractOrder(array $world, array $overrides = [], array $items = []): SubcontractOrder
{
    $order = SubcontractOrder::query()->create([
        'company_id' => $world['branch']->company_id,
        'branch_id' => $world['branch']->id,
        'supplier_id' => $world['supplier']->id,
        'bill_of_material_id' => $world['bom']->id,
        'order_number' => 'SCO-TEST-' . strtoupper(bin2hex(random_bytes(4))),
        'status' => SubcontractOrder::STATUS_DRAFT,
        ...$overrides,
    ]);

    foreach ($items === [] ? [['product_id' => $world['finished']->id, 'quantity_sent' => '10.0000']] : $items as $item) {
        $order->items()->create([
            'product_id' => $item['product_id'],
            'quantity_sent' => $item['quantity_sent'],
            'quantity_returned' => $item['quantity_returned'] ?? '0',
            'quantity_scrap' => $item['quantity_scrap'] ?? '0',
            'unit_cost' => $item['unit_cost'] ?? '0',
        ]);
    }

    return $order->refresh();
}

function subcontractStock(Product $product, Warehouse $warehouse, string $quantity): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'adjustment_in',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'balance_after' => $quantity,
        'unit_cost' => '10.00',
        'moved_at' => now()->subDay(),
    ]);
}

test('CRUD membuat pesanan, menampilkan total BCMath, dan menyinkronkan item', function () {
    $world = subcontractWorld();

    $created = postJson('/api/subcontract-orders', subcontractPayload($world))
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.items.0.quantity_sent', '10.0000')
        ->assertJsonPath('data.totals.quantity_remaining', '10.0000');

    $ulid = $created->json('data.ulid');
    expect($ulid)->toBeString()->toHaveLength(26);

    getJson("/api/subcontract-orders/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid);

    getJson('/api/subcontract-orders')
        ->assertOk()
        ->assertJsonPath('summary.draft', 1);

    putJson("/api/subcontract-orders/{$ulid}", [
        'items' => [
            ['product_id' => $world['material']->id, 'quantity_sent' => '4.5000', 'unit_cost' => '2.2500'],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.items.0.product_id', $world['material']->id)
        ->assertJsonPath('data.items.0.quantity_remaining', '4.5000')
        ->assertJsonPath('data.items.0.unit_cost', '2.2500');

    expect(SubcontractOrder::query()->where('ulid', $ulid)->firstOrFail()->items()->count())->toBe(1);
});

test('alur release lalu issue memposting stock movement keluar dan issue rows', function () {
    $world = subcontractWorld();
    $order = subcontractOrder($world);
    subcontractStock($world['material'], $world['warehouse'], '100.0000');

    postJson("/api/subcontract-orders/{$order->ulid}/release")
        ->assertOk()
        ->assertJsonPath('data.status', 'issued');

    postJson("/api/subcontract-orders/{$order->ulid}/issue", [
        'issued_at' => now()->toDateString(),
        'components' => [
            [
                'product_id' => $world['material']->id,
                'warehouse_id' => $world['warehouse']->id,
                'quantity' => '5.0000',
                'unit_cost' => '10.0000',
            ],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress');

    $issue = SubcontractComponentIssue::query()->where('subcontract_order_id', $order->id)->firstOrFail();
    $movement = StockMovement::query()->whereKey($issue->stock_movement_id)->firstOrFail();

    expect($issue->quantity)->toBe('5.0000')
        ->and($movement->movement_type)->toBe('subcontract_issue')
        ->and($movement->reference_type)->toBe(SubcontractOrder::class)
        ->and($movement->reference_id)->toBe($order->id)
        ->and($movement->quantity_out)->toBe('5.00')
        ->and($movement->balance_after)->toBe('95.00');

    getJson("/api/subcontract-component-issues?subcontract_order_id={$order->id}")
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $issue->ulid)
        ->assertJsonPath('data.0.quantity', '5.0000');
});

test('stok kurang ditolak 422 tanpa issue row dan status tetap issued', function () {
    $world = subcontractWorld();
    $order = subcontractOrder($world, ['status' => SubcontractOrder::STATUS_ISSUED]);
    subcontractStock($world['material'], $world['warehouse'], '1.0000');

    postJson("/api/subcontract-orders/{$order->ulid}/issue", [
        'components' => [
            ['product_id' => $world['material']->id, 'warehouse_id' => $world['warehouse']->id, 'quantity' => '5.0000'],
        ],
    ])->assertStatus(422);

    expect(SubcontractComponentIssue::query()->count())->toBe(0)
        ->and($order->refresh()->status)->toBe(SubcontractOrder::STATUS_ISSUED);
});

test('transisi status tidak sah ditolak 422 dengan error_code stabil', function () {
    $world = subcontractWorld();

    $draft = subcontractOrder($world);
    postJson("/api/subcontract-orders/{$draft->ulid}/issue", [
        'components' => [
            ['product_id' => $world['material']->id, 'warehouse_id' => $world['warehouse']->id, 'quantity' => '1.0000'],
        ],
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_issuable');

    $issued = subcontractOrder($world, ['status' => SubcontractOrder::STATUS_ISSUED]);
    putJson("/api/subcontract-orders/{$issued->ulid}", ['notes' => 'ubah'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_editable');

    postJson("/api/subcontract-orders/{$issued->ulid}/release")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_releasable');

    $completed = subcontractOrder($world, ['status' => SubcontractOrder::STATUS_COMPLETED]);
    postJson("/api/subcontract-orders/{$completed->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_cancellable');

    postJson('/api/subcontract-orders', ['status' => 'issued', ...subcontractPayload($world)])
        ->assertStatus(422);
});

test('anti-IDOR lintas perusahaan dan cabang selalu 404 tanpa oracle', function () {
    $world = subcontractWorld();

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreign = [
        ...$world,
        'branch' => $foreignBranch,
        'supplier' => Supplier::factory()->create(['branch_id' => $foreignBranch->id]),
        'finished' => Product::factory()->create(['type' => 'finished_good', 'branch_id' => $foreignBranch->id]),
    ];
    $foreignOrder = subcontractOrder($foreign);

    foreach (['release', 'issue', 'cancel'] as $action) {
        postJson("/api/subcontract-orders/{$foreignOrder->ulid}/{$action}", ['bukan' => 'valid'])->assertNotFound();
        postJson("/api/subcontract-orders/{$foreignOrder->ulid}/{$action}", [])->assertNotFound();
    }

    getJson("/api/subcontract-orders/{$foreignOrder->ulid}")->assertNotFound();
    putJson("/api/subcontract-orders/{$foreignOrder->ulid}", ['bukan' => 'valid'])->assertNotFound();
    deleteJson("/api/subcontract-orders/{$foreignOrder->ulid}")->assertNotFound();

    $listed = collect(getJson('/api/subcontract-orders')->assertOk()->json('data'))->pluck('ulid');
    expect($listed)->not->toContain($foreignOrder->ulid);

    // Cabang lain dalam perusahaan yang sama juga tidak terlihat oleh user ber-cabang.
    $siblingBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $sibling = [
        ...$world,
        'branch' => $siblingBranch,
        'supplier' => Supplier::factory()->create(['branch_id' => $siblingBranch->id]),
        'finished' => Product::factory()->create(['type' => 'finished_good', 'branch_id' => $siblingBranch->id]),
    ];
    $siblingOrder = subcontractOrder($sibling);

    getJson("/api/subcontract-orders/{$siblingOrder->ulid}")->assertNotFound();
});

test('payload relasi lintas perusahaan ditolak 422 seragam saat create', function () {
    $world = subcontractWorld();
    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignSupplier = Supplier::factory()->create(['branch_id' => $foreignBranch->id]);
    $foreignProduct = Product::factory()->create(['type' => 'finished_good', 'branch_id' => $foreignBranch->id]);

    postJson('/api/subcontract-orders', subcontractPayload($world, ['supplier_id' => $foreignSupplier->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('supplier_id');

    postJson('/api/subcontract-orders', subcontractPayload($world, [
        'items' => [['product_id' => $foreignProduct->id, 'quantity_sent' => '1.0000']],
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.product_id');
});

test('komponen di luar cakupan dan duplikat produk ditolak 422 tanpa efek stok', function () {
    $world = subcontractWorld();
    $order = subcontractOrder($world, ['status' => SubcontractOrder::STATUS_ISSUED]);
    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $foreignBranch->id]);
    subcontractStock($world['material'], $world['warehouse'], '100.0000');

    postJson("/api/subcontract-orders/{$order->ulid}/issue", [
        'components' => [
            ['product_id' => $world['material']->id, 'warehouse_id' => $foreignWarehouse->id, 'quantity' => '1.0000'],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors('components');

    postJson('/api/subcontract-orders', subcontractPayload($world, [
        'items' => [
            ['product_id' => $world['finished']->id, 'quantity_sent' => '1.0000'],
            ['product_id' => $world['finished']->id, 'quantity_sent' => '2.0000'],
        ],
    ]))->assertStatus(422)->assertJsonValidationErrors('items.1.product_id');

    expect(StockMovement::query()->where('movement_type', 'subcontract_issue')->count())->toBe(0);
});

test('partial PUT mempertahankan field dan item yang tidak dikirim', function () {
    $world = subcontractWorld();
    $order = subcontractOrder($world, ['notes' => 'awal']);

    putJson("/api/subcontract-orders/{$order->ulid}", ['notes' => 'diperbarui'])
        ->assertOk()
        ->assertJsonPath('data.notes', 'diperbarui')
        ->assertJsonPath('data.supplier_id', $world['supplier']->id)
        ->assertJsonPath('data.bill_of_material_id', $world['bom']->id)
        ->assertJsonPath('data.branch_id', $world['branch']->id)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.items.0.quantity_sent', '10.0000');
});

test('delete guard pesanan, produk, supplier, dan cabang menjadi 422 terlokalisasi', function () {
    $world = subcontractWorld([
        'product', 'product.delete',
        'supplier', 'supplier.delete',
        'branch', 'branch.delete',
    ]);
    $order = subcontractOrder($world);

    deleteJson("/api/subcontract-orders/{$order->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_has_items');

    deleteJson("/api/products/{$world['finished']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.product_in_use');

    deleteJson("/api/suppliers/{$world['supplier']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'supplier.has_subcontract_orders');

    deleteJson("/api/branches/{$world['branch']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'branch.has_subcontract_orders');
});
