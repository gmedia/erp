<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqQuote;
use App\Models\PurchaseRfqSupplier;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('purchase-rfqs');

function purchaseRfqDefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
}

function purchaseRfqBranch(Company $company, array $overrides = []): Branch
{
    return Branch::factory()->create(['company_id' => $company->id, ...$overrides]);
}

/**
 * @param  list<string>  $permissions
 */
function purchaseRfqBranchActor(Branch $branch, array $permissions): User
{
    $user = CreatesBranchScopedUser::make($branch->id, $permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @param  list<string>  $permissions
 */
function purchaseRfqCompanyActor(Company $company, array $permissions): User
{
    $user = createCompanyUser($company, $permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @return array{
 *     company: Company,
 *     branch: Branch,
 *     warehouse: Warehouse,
 *     unit: Unit,
 *     product: Product,
 *     supplierA: Supplier,
 *     supplierB: Supplier
 * }
 */
function purchaseRfqSetup(Company $company, ?Branch $branch = null): array
{
    $branch ??= purchaseRfqBranch($company);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $unit = Unit::factory()->create();
    $productCategory = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'product_category_id' => $productCategory->id,
        'status' => 'active',
    ]);
    $supplierCategory = SupplierCategory::factory()->create();
    $supplierA = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'category_id' => $supplierCategory->id,
        'status' => 'active',
    ]);
    $supplierB = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'category_id' => $supplierCategory->id,
        'status' => 'active',
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'unit' => $unit,
        'product' => $product,
        'supplierA' => $supplierA,
        'supplierB' => $supplierB,
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function purchaseRfqPayload(array $fixture, array $overrides = []): array
{
    return array_merge([
        'title' => 'Pengadaan Bahan Baku Kuartal Tiga',
        'due_date' => now()->addDays(7)->toDateString(),
        'currency_code' => 'IDR',
        'branch_id' => $fixture['branch']->id,
        'items' => [[
            'product_id' => $fixture['product']->id,
            'unit_id' => $fixture['unit']->id,
            'description' => 'Bahan baku utama',
            'quantity' => '10.0000',
            'target_unit_price' => '1000.0000',
        ]],
        'suppliers' => [
            ['supplier_id' => $fixture['supplierA']->id],
            ['supplier_id' => $fixture['supplierB']->id],
        ],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $overrides
 */
function purchaseRfqCreate(array $fixture, array $overrides = []): PurchaseRfq
{
    $response = postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, $overrides))
        ->assertCreated();

    return PurchaseRfq::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
}

function purchaseRfqSend(PurchaseRfq $rfq): void
{
    postJson("/api/purchase-rfqs/{$rfq->ulid}/send")->assertOk();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function purchaseRfqQuote(
    PurchaseRfq $rfq,
    int $supplierId,
    int $itemId,
    string $unitPrice,
    ?int $leadTimeDays = null,
    array $overrides = [],
): void {
    postJson("/api/purchase-rfqs/{$rfq->ulid}/quotes", array_merge([
        'supplier_id' => $supplierId,
        'purchase_rfq_item_id' => $itemId,
        'unit_price' => $unitPrice,
        'lead_time_days' => $leadTimeDays,
    ], $overrides))->assertOk();
}

function purchaseRfqCreateAsSystem(array $fixture): PurchaseRfq
{
    return PurchaseRfq::factory()->create([
        'company_id' => $fixture['company']->id,
        'branch_id' => $fixture['branch']->id,
        'number' => 'RFQ-SYSTEM-0001',
    ]);
}

test('draft CRUD generates company-scoped number, filters list, and blocks non-draft modification', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.delete',
        'purchase_rfq.award',
    ]);

    $created = purchaseRfqCreate($fixture);
    $year = now()->format('Y');

    expect($created->ulid)->toHaveLength(26)
        ->and($created->number)->toBe("RFQ-{$year}-0001")
        ->and($created->status)->toBe('draft')
        ->and($created->items)->toHaveCount(1)
        ->and($created->suppliers)->toHaveCount(2);

    $second = purchaseRfqCreate($fixture, ['title' => 'Pengadaan Kedua']);
    expect($second->number)->toBe("RFQ-{$year}-0002");

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherBranch = purchaseRfqBranch($otherCompany);
    $otherFixture = purchaseRfqSetup($otherCompany, $otherBranch);
    purchaseRfqCompanyActor($otherCompany, [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.delete',
    ]);
    $otherCreated = purchaseRfqCreate($otherFixture);
    expect($otherCreated->number)->toBe("RFQ-{$year}-0001");

    purchaseRfqBranchActor($fixture['branch'], ['purchase_rfq']);
    $index = getJson('/api/purchase-rfqs?status=draft&search=Kedua&per_page=10')->assertOk();
    expect(collect($index->json('data'))->pluck('number')->all())->toBe([$second->number])
        ->and($index->json('meta.total'))->toBe(1);

    getJson("/api/purchase-rfqs/{$created->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $created->id)
        ->assertJsonPath('data.ulid', $created->ulid)
        ->assertJsonStructure(['data' => ['items', 'suppliers', 'quotes']]);

    getJson("/api/purchase-rfqs/{$created->id}")->assertNotFound();

    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.delete',
        'purchase_rfq.award',
    ]);

    $itemId = $created->items()->value('id');
    $update = putJson("/api/purchase-rfqs/{$created->ulid}", [
        'title' => 'Judul Diperbarui',
        'items' => [[
            'product_id' => $fixture['product']->id,
            'unit_id' => $fixture['unit']->id,
            'description' => 'Item pengganti',
            'quantity' => '5.0000',
            'target_unit_price' => '250.0000',
        ]],
        'suppliers' => [['supplier_id' => $fixture['supplierA']->id]],
    ])->assertOk();

    expect($update->json('data.title'))->toBe('Judul Diperbarui')
        ->and($update->json('data.items'))->toHaveCount(1)
        ->and($update->json('data.items.0.description'))->toBe('Item pengganti')
        ->and($update->json('data.suppliers'))->toHaveCount(1)
        ->and($itemId)->not->toBeNull();

    purchaseRfqSend($created);

    putJson("/api/purchase-rfqs/{$created->ulid}", ['title' => 'Tidak boleh'])->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.not_draft');
    deleteJson("/api/purchase-rfqs/{$created->ulid}")->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.not_draft');

    deleteJson("/api/purchase-rfqs/{$second->ulid}")->assertNoContent();
    expect(PurchaseRfq::withTrashed()->whereKey($second->id)->firstOrFail()->trashed())->toBeTrue();
});

test('send requires at least one item and one supplier and records invitation timestamps', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
    ]);

    $empty = purchaseRfqCreate($fixture, ['items' => [], 'suppliers' => []]);
    postJson("/api/purchase-rfqs/{$empty->ulid}/send")->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.incomplete');

    $noSupplier = purchaseRfqCreate($fixture, ['suppliers' => []]);
    postJson("/api/purchase-rfqs/{$noSupplier->ulid}/send")->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.incomplete');

    $noItem = purchaseRfqCreate($fixture, ['items' => []]);
    postJson("/api/purchase-rfqs/{$noItem->ulid}/send")->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.incomplete');

    $ready = purchaseRfqCreate($fixture);
    $response = postJson("/api/purchase-rfqs/{$ready->ulid}/send")->assertOk();
    expect($response->json('data.status'))->toBe('sent')
        ->and($response->json('data.sent_at'))->not->toBeNull();

    expect(PurchaseRfqSupplier::query()
        ->where('purchase_rfq_id', $ready->id)
        ->whereNotNull('invited_at')
        ->count())->toBe(2);

    postJson("/api/purchase-rfqs/{$ready->ulid}/send")->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.invalid_status');
});

test('supplier quotes upsert, move RFQ to evaluating, and reject invalid status or foreign references', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.delete',
    ]);

    $rfq = purchaseRfqCreate($fixture);
    $itemId = $rfq->items()->value('id');

    postJson("/api/purchase-rfqs/{$rfq->ulid}/quotes", [
        'supplier_id' => $fixture['supplierA']->id,
        'purchase_rfq_item_id' => $itemId,
        'unit_price' => '1000.0000',
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.invalid_status');

    purchaseRfqSend($rfq);

    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemId, '950.5000', 4, [
        'validity_date' => now()->addDays(10)->toDateString(),
        'notes' => 'Harga termasuk pengiriman',
    ]);

    $quote = PurchaseRfqQuote::query()->where('purchase_rfq_id', $rfq->id)->firstOrFail();
    expect((string) $quote->unit_price)->toBe('950.5000')
        ->and($quote->lead_time_days)->toBe(4)
        ->and($rfq->refresh()->status)->toBe('evaluating');

    $pivot = PurchaseRfqSupplier::query()
        ->where('purchase_rfq_id', $rfq->id)
        ->where('supplier_id', $fixture['supplierA']->id)
        ->firstOrFail();
    expect($pivot->status)->toBe('quoted')
        ->and($pivot->responded_at)->not->toBeNull();

    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemId, '940.0000', 3);
    expect(PurchaseRfqQuote::query()->where('purchase_rfq_id', $rfq->id)->count())->toBe(1)
        ->and((string) PurchaseRfqQuote::query()->where('purchase_rfq_id', $rfq->id)->firstOrFail()->unit_price)->toBe('940.0000');

    $uninvitedSupplier = Supplier::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'category_id' => $fixture['supplierA']->category_id,
        'status' => 'active',
    ]);
    postJson("/api/purchase-rfqs/{$rfq->ulid}/quotes", [
        'supplier_id' => $uninvitedSupplier->id,
        'purchase_rfq_item_id' => $itemId,
        'unit_price' => '900.0000',
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.invalid_reference');

    $otherRfq = purchaseRfqCreate($fixture, ['title' => 'RFQ lain']);
    $foreignItemId = $otherRfq->items()->value('id');
    postJson("/api/purchase-rfqs/{$rfq->ulid}/quotes", [
        'supplier_id' => $fixture['supplierA']->id,
        'purchase_rfq_item_id' => $foreignItemId,
        'unit_price' => '900.0000',
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.invalid_reference');

    postJson("/api/purchase-rfqs/{$rfq->ulid}/cancel", ['reason' => 'Dibatalkan'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    postJson("/api/purchase-rfqs/{$rfq->ulid}/quotes", [
        'supplier_id' => $fixture['supplierA']->id,
        'purchase_rfq_item_id' => $itemId,
        'unit_price' => '900.0000',
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.invalid_status');
});

test('comparison matrix uses BCMath totals, flags lowest price and fastest lead time, and recommends lowest complete bid', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.award',
    ]);

    $supplierC = Supplier::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'category_id' => $fixture['supplierA']->category_id,
        'status' => 'active',
    ]);

    $rfq = purchaseRfqCreate($fixture, [
        'title' => 'Perbandingan BCMath',
        'items' => [
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item A',
                'quantity' => '2.0000',
            ],
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item B',
                'quantity' => '3.0000',
            ],
        ],
        'suppliers' => [
            ['supplier_id' => $fixture['supplierA']->id],
            ['supplier_id' => $fixture['supplierB']->id],
            ['supplier_id' => $supplierC->id],
        ],
    ]);
    purchaseRfqSend($rfq);
    $items = $rfq->items()->orderBy('id')->get();
    $itemA = $items[0];
    $itemB = $items[1];

    // A complete: 2 * 100.10 + 3 * 200.20 = 200.20 + 600.60 = 800.80
    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemA->id, '100.1000', 5);
    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemB->id, '200.2000', 4);

    // B complete: 2 * 90.00 + 3 * 250.00 = 180.00 + 750.00 = 930.00
    purchaseRfqQuote($rfq, $fixture['supplierB']->id, $itemA->id, '90.0000', 2);
    purchaseRfqQuote($rfq, $fixture['supplierB']->id, $itemB->id, '250.0000', 3);

    // C incomplete but cheapest item A: 2 * 80.00 = 160.00
    purchaseRfqQuote($rfq, $supplierC->id, $itemA->id, '80.0000', 1);

    $comparison = getJson("/api/purchase-rfqs/{$rfq->ulid}/comparison")->assertOk()->json('data');

    expect($comparison['recommended_supplier_id'])->toBe($fixture['supplierA']->id)
        ->and($comparison['recommended_total_amount'])->toBe('800.80');

    $itemAPayload = collect($comparison['items'])->firstWhere('id', $itemA->id);
    $itemBPayload = collect($comparison['items'])->firstWhere('id', $itemB->id);

    expect($itemAPayload['lowest_unit_price'])->toBe('80.0000')
        ->and($itemAPayload['fastest_lead_time_days'])->toBe(1)
        ->and($itemBPayload['lowest_unit_price'])->toBe('200.2000')
        ->and($itemBPayload['fastest_lead_time_days'])->toBe(3);

    $supplierAPayload = collect($comparison['suppliers'])->firstWhere('supplier_id', $fixture['supplierA']->id);
    $supplierBPayload = collect($comparison['suppliers'])->firstWhere('supplier_id', $fixture['supplierB']->id);
    $supplierCPayload = collect($comparison['suppliers'])->firstWhere('supplier_id', $supplierC->id);

    expect($supplierAPayload['complete'])->toBeTrue()
        ->and($supplierAPayload['is_complete'])->toBeTrue()
        ->and($supplierAPayload['total_amount'])->toBe('800.80')
        ->and($supplierAPayload['is_recommended'])->toBeTrue()
        ->and($supplierBPayload['complete'])->toBeTrue()
        ->and($supplierBPayload['total_amount'])->toBe('930.00')
        ->and($supplierBPayload['is_recommended'])->toBeFalse()
        ->and($supplierCPayload['complete'])->toBeFalse()
        ->and($supplierCPayload['total_amount'])->toBe('160.00')
        ->and($supplierCPayload['is_recommended'])->toBeFalse();

    $quoteAOnItemA = collect($supplierAPayload['quotes'])->firstWhere('purchase_rfq_item_id', $itemA->id);
    expect($quoteAOnItemA['is_lowest_unit_price'])->toBeFalse()
        ->and($quoteAOnItemA['is_fastest_lead_time'])->toBeFalse()
        ->and($quoteAOnItemA['line_total'])->toBe('200.20');

    $quoteCOnItemA = collect($supplierCPayload['quotes'])->firstWhere('purchase_rfq_item_id', $itemA->id);
    expect($quoteCOnItemA['is_lowest_unit_price'])->toBeTrue()
        ->and($quoteCOnItemA['is_fastest_lead_time'])->toBeTrue();
});

test('award creates a draft purchase order from the winning quotes and rejects double award or incomplete bids', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.award',
    ]);

    $rfq = purchaseRfqCreate($fixture, [
        'items' => [
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item A',
                'quantity' => '2.0000',
            ],
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item B',
                'quantity' => '4.0000',
            ],
        ],
        'suppliers' => [
            ['supplier_id' => $fixture['supplierA']->id],
            ['supplier_id' => $fixture['supplierB']->id],
        ],
    ]);
    purchaseRfqSend($rfq);
    $items = $rfq->items()->orderBy('id')->get();
    $itemA = $items[0];
    $itemB = $items[1];

    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemA->id, '100.0000', 4);
    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemB->id, '200.0000', 5);
    purchaseRfqQuote($rfq, $fixture['supplierB']->id, $itemA->id, '90.0000', 2);

    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertOk();

    $rfq->refresh();
    $order = PurchaseOrder::query()->whereKey($rfq->awarded_purchase_order_id)->firstOrFail();

    expect($rfq->status)->toBe('awarded')
        ->and($rfq->awarded_supplier_id)->toBe($fixture['supplierA']->id)
        ->and($rfq->awarded_purchase_order_id)->toBe($order->id)
        ->and($rfq->awarded_at)->not->toBeNull()
        ->and($order->status)->toBe('draft')
        ->and($order->supplier_id)->toBe($fixture['supplierA']->id)
        ->and($order->warehouse_id)->toBe($fixture['warehouse']->id)
        ->and($order->currency)->toBe('IDR')
        ->and((string) $order->subtotal)->toBe('1000.00')
        ->and((string) $order->grand_total)->toBe('1000.00')
        ->and($order->items)->toHaveCount(2);

    $orderItems = $order->items()->orderBy('id')->get();
    expect((string) $orderItems[0]->unit_price)->toBe('100.00')
        ->and((string) $orderItems[0]->line_total)->toBe('200.00')
        ->and((string) $orderItems[1]->unit_price)->toBe('200.00')
        ->and((string) $orderItems[1]->line_total)->toBe('800.00');

    expect(PurchaseRfqQuote::query()
        ->where('purchase_rfq_id', $rfq->id)
        ->where('purchase_rfq_supplier_id', PurchaseRfqSupplier::query()->where('purchase_rfq_id', $rfq->id)->where('supplier_id', $fixture['supplierA']->id)->value('id'))
        ->where('is_selected', true)
        ->count())->toBe(2)
        ->and(PurchaseRfqQuote::query()
            ->where('purchase_rfq_id', $rfq->id)
            ->where('purchase_rfq_supplier_id', PurchaseRfqSupplier::query()->where('purchase_rfq_id', $rfq->id)->where('supplier_id', $fixture['supplierB']->id)->value('id'))
            ->where('is_selected', true)
            ->count())->toBe(0);

    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.already_awarded');

    // Incomplete supplier cannot win a fresh RFQ.
    $incomplete = purchaseRfqCreate($fixture, [
        'title' => 'Penawaran Tidak Lengkap',
        'items' => [
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item A',
                'quantity' => '1.0000',
            ],
            [
                'product_id' => $fixture['product']->id,
                'unit_id' => $fixture['unit']->id,
                'description' => 'Item B',
                'quantity' => '1.0000',
            ],
        ],
    ]);
    purchaseRfqSend($incomplete);
    $incompleteItems = $incomplete->items()->orderBy('id')->get();
    purchaseRfqQuote($incomplete, $fixture['supplierB']->id, $incompleteItems[0]->id, '50.0000', 1);

    postJson("/api/purchase-rfqs/{$incomplete->ulid}/award", [
        'supplier_id' => $fixture['supplierB']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.incomplete_quote');

    // Item without product/unit cannot become a PO line.
    $serviceRfq = purchaseRfqCreate($fixture, [
        'title' => 'Item Tanpa Produk',
        'items' => [[
            'product_id' => null,
            'unit_id' => null,
            'description' => 'Jasa konsultasi',
            'quantity' => '1.0000',
        ]],
    ]);
    purchaseRfqSend($serviceRfq);
    $serviceItemId = $serviceRfq->items()->value('id');
    purchaseRfqQuote($serviceRfq, $fixture['supplierA']->id, $serviceItemId, '500000.0000', 2);

    postJson("/api/purchase-rfqs/{$serviceRfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.item_incomplete');
});

test('cancel allows draft, sent, and evaluating but rejects awarded or cancelled RFQs', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.award',
    ]);

    $draft = purchaseRfqCreate($fixture);
    $response = postJson("/api/purchase-rfqs/{$draft->ulid}/cancel", ['reason' => 'Tidak jadi dibeli'])->assertOk();
    expect($response->json('data.status'))->toBe('cancelled')
        ->and($response->json('data.cancelled_at'))->not->toBeNull()
        ->and($response->json('data.cancellation_reason'))->toBe('Tidak jadi dibeli');

    postJson("/api/purchase-rfqs/{$draft->ulid}/cancel", ['reason' => 'Lagi'])->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.not_cancellable');

    $sent = purchaseRfqCreate($fixture);
    purchaseRfqSend($sent);
    postJson("/api/purchase-rfqs/{$sent->ulid}/cancel", ['reason' => 'Batal terkirim'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $evaluating = purchaseRfqCreate($fixture);
    purchaseRfqSend($evaluating);
    $itemId = $evaluating->items()->value('id');
    purchaseRfqQuote($evaluating, $fixture['supplierA']->id, $itemId, '100.0000', 1);
    postJson("/api/purchase-rfqs/{$evaluating->ulid}/cancel", ['reason' => 'Batal evaluasi'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $awarded = purchaseRfqCreate($fixture);
    purchaseRfqSend($awarded);
    $awardedItemId = $awarded->items()->value('id');
    purchaseRfqQuote($awarded, $fixture['supplierA']->id, $awardedItemId, '100.0000', 1);
    postJson("/api/purchase-rfqs/{$awarded->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertOk();

    postJson("/api/purchase-rfqs/{$awarded->ulid}/cancel", ['reason' => 'Terlambat'])->assertStatus(422)
        ->assertJsonPath('error_code', 'purchase_rfq.not_cancellable');

    // Award before any quote/evaluation is rejected.
    $fresh = purchaseRfqCreate($fixture);
    purchaseRfqSend($fresh);
    postJson("/api/purchase-rfqs/{$fresh->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.incomplete_quote');

    // Award on draft is invalid.
    $draftAward = purchaseRfqCreate($fixture);
    postJson("/api/purchase-rfqs/{$draftAward->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'purchase_rfq.invalid_status');
});

test('company and branch isolation rejects foreign references with 403 before validation', function () {
    $company = purchaseRfqDefaultCompany();
    $branch = purchaseRfqBranch($company);
    $fixture = purchaseRfqSetup($company, $branch);
    purchaseRfqBranchActor($branch, [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
        'purchase_rfq.delete',
        'purchase_rfq.award',
    ]);

    $rfq = purchaseRfqCreate($fixture);

    // Foreign company.
    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = purchaseRfqBranch($foreignCompany);
    $foreignFixture = purchaseRfqSetup($foreignCompany, $foreignBranch);
    $foreignRfq = PurchaseRfq::factory()->create([
        'company_id' => $foreignCompany->id,
        'branch_id' => $foreignBranch->id,
        'number' => 'RFQ-FOREIGN-0001',
    ]);
    $foreignPr = PurchaseRequest::factory()->create([
        'branch_id' => $foreignBranch->id,
        'status' => 'draft',
    ]);

    getJson("/api/purchase-rfqs/{$foreignRfq->ulid}")->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/purchase-rfqs/{$foreignRfq->ulid}", ['title' => 'X'])->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    deleteJson("/api/purchase-rfqs/{$foreignRfq->ulid}")->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'branch_id' => $foreignBranch->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'suppliers' => [['supplier_id' => $foreignFixture['supplierA']->id]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    $supplierIdsPayload = purchaseRfqPayload($fixture);
    unset($supplierIdsPayload['suppliers']);
    $supplierIdsPayload['supplier_ids'] = [$foreignFixture['supplierA']->id];
    postJson('/api/purchase-rfqs', $supplierIdsPayload)->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'items' => [[
            'product_id' => $foreignFixture['product']->id,
            'unit_id' => $fixture['unit']->id,
            'description' => 'Asing',
            'quantity' => '1.0000',
        ]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'purchase_request_id' => $foreignPr->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    // Same company, different branch.
    $branchTwo = purchaseRfqBranch($company);
    $branchTwoFixture = purchaseRfqSetup($company, $branchTwo);
    $branchTwoPr = PurchaseRequest::factory()->create([
        'branch_id' => $branchTwo->id,
        'status' => 'draft',
    ]);
    $branchTwoRfq = PurchaseRfq::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchTwo->id,
        'number' => 'RFQ-BRANCH2-0001',
    ]);

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'branch_id' => $branchTwo->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'suppliers' => [['supplier_id' => $branchTwoFixture['supplierA']->id]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    $branchSupplierIdsPayload = purchaseRfqPayload($fixture);
    unset($branchSupplierIdsPayload['suppliers']);
    $branchSupplierIdsPayload['supplier_ids'] = [$branchTwoFixture['supplierA']->id];
    postJson('/api/purchase-rfqs', $branchSupplierIdsPayload)->assertForbidden()
        ->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'items' => [[
            'product_id' => $branchTwoFixture['product']->id,
            'unit_id' => $fixture['unit']->id,
            'description' => 'Cabang lain',
            'quantity' => '1.0000',
        ]],
    ]))->assertForbidden()->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture, [
        'purchase_request_id' => $branchTwoPr->id,
    ]))->assertForbidden()->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    getJson("/api/purchase-rfqs/{$branchTwoRfq->ulid}")->assertNotFound();

    purchaseRfqSend($rfq);
    $itemId = $rfq->items()->value('id');
    purchaseRfqQuote($rfq, $fixture['supplierA']->id, $itemId, '100.0000', 1);

    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $branchTwoFixture['warehouse']->id,
    ])->assertForbidden()->assertJsonPath('error_code', 'purchase_rfq.scope_forbidden');

    // Foreign company warehouse is rejected by company middleware.
    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $foreignFixture['warehouse']->id,
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('permission middleware protects read, create, edit, delete, and award actions', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);

    purchaseRfqBranchActor($fixture['branch'], []);
    getJson('/api/purchase-rfqs')->assertForbidden()->assertJsonPath('error_code', 'permission.denied');

    purchaseRfqBranchActor($fixture['branch'], ['purchase_rfq']);
    $rfq = purchaseRfqCreateAsSystem($fixture);

    getJson('/api/purchase-rfqs')->assertOk();
    getJson("/api/purchase-rfqs/{$rfq->ulid}")->assertOk();
    getJson("/api/purchase-rfqs/{$rfq->ulid}/comparison")->assertOk();
    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture))->assertForbidden();
    putJson("/api/purchase-rfqs/{$rfq->ulid}", ['title' => 'X'])->assertForbidden();
    deleteJson("/api/purchase-rfqs/{$rfq->ulid}")->assertForbidden();
    postJson("/api/purchase-rfqs/{$rfq->ulid}/send")->assertForbidden();
    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertForbidden();

    purchaseRfqBranchActor($fixture['branch'], [
        'purchase_rfq',
        'purchase_rfq.create',
        'purchase_rfq.edit',
    ]);
    postJson('/api/purchase-rfqs', purchaseRfqPayload($fixture))->assertCreated();
    postJson("/api/purchase-rfqs/{$rfq->ulid}/award", [
        'supplier_id' => $fixture['supplierA']->id,
        'warehouse_id' => $fixture['warehouse']->id,
    ])->assertForbidden();
});

test('index eager-loads creator and updater without per-row lazy queries', function () {
    $company = purchaseRfqDefaultCompany();
    $fixture = purchaseRfqSetup($company);
    $creator = User::factory()->create(['name' => 'Pembuat RFQ']);
    $updater = User::factory()->create(['name' => 'Penyunting RFQ']);

    foreach (range(1, 12) as $number) {
        PurchaseRfq::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $fixture['branch']->id,
            'number' => sprintf('RFQ-PERF-%04d', $number),
            'created_by' => $creator->id,
            'updated_by' => $updater->id,
        ]);
    }

    purchaseRfqBranchActor($fixture['branch'], ['purchase_rfq']);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $response = getJson('/api/purchase-rfqs?per_page=15')->assertOk();
        $queryCount = count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }

    expect($response->json('meta.total'))->toBe(12)
        ->and($response->json('data.0.creator.name'))->toBe('Pembuat RFQ')
        ->and($response->json('data.0.updater.name'))->toBe('Penyunting RFQ')
        ->and($queryCount)->toBeLessThanOrEqual(12);
});
