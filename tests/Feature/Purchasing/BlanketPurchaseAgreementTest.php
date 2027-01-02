<?php

use App\Models\BlanketPurchaseAgreement;
use App\Models\BlanketPurchaseAgreementItem;
use App\Models\BlanketPurchaseAgreementRelease;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('blanket-agreements');

/**
 * @return list<string>
 */
function blanketTestPermissions(): array
{
    return [
        'blanket_agreement',
        'blanket_agreement.create',
        'blanket_agreement.edit',
        'blanket_agreement.delete',
        'blanket_agreement.activate',
        'blanket_agreement.release',
        'blanket_agreement.close',
    ];
}

function blanketTestCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

function blanketTestBranch(?Company $company = null): Branch
{
    return Branch::factory()->create([
        'company_id' => ($company ?? blanketTestCompany())->id,
    ]);
}

/**
 * @param  list<string>  $extraPermissions
 */
function blanketTestUser(array $extraPermissions = [], ?Company $company = null): User
{
    $user = createCompanyUser(
        $company ?? blanketTestCompany(),
        array_values(array_unique([...blanketTestPermissions(), ...$extraPermissions])),
    );
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function blanketTestSupplier(?Branch $branch = null): Supplier
{
    return Supplier::factory()->create([
        'branch_id' => ($branch ?? blanketTestBranch())->id,
    ]);
}

function blanketTestProduct(?Branch $branch = null): Product
{
    return Product::factory()->create([
        'branch_id' => ($branch ?? blanketTestBranch())->id,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function blanketTestPayload(array $overrides = []): array
{
    $supplier = blanketTestSupplier();
    $product = blanketTestProduct();
    $unit = Unit::factory()->create();

    return array_merge([
        'supplier_id' => $supplier->id,
        'title' => 'Kontrak Tahunan Perlengkapan Kantor',
        'currency_code' => 'IDR',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'max_amount' => '10000000.0000',
        'terms' => 'Harga tetap selama periode kontrak.',
        'notes' => 'Kontrak pengadaan rutin.',
        'items' => [
            [
                'product_id' => $product->id,
                'unit_id' => $unit->id,
                'description' => 'Kertas A4 80gsm',
                'agreed_unit_price' => '50000.0000',
                'contracted_qty' => '10.0000',
            ],
        ],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function blanketTestCreateDraft(array $overrides = []): BlanketPurchaseAgreement
{
    $response = postJson('/api/blanket-agreements', blanketTestPayload($overrides))
        ->assertCreated();

    return BlanketPurchaseAgreement::query()
        ->where('ulid', $response->json('data.ulid'))
        ->firstOrFail();
}

function blanketTestActivate(BlanketPurchaseAgreement $agreement): void
{
    postJson("/api/blanket-agreements/{$agreement->ulid}/activate")->assertOk();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function blanketTestActiveAgreement(array $overrides = []): BlanketPurchaseAgreement
{
    $agreement = blanketTestCreateDraft($overrides);
    blanketTestActivate($agreement);

    return $agreement->refresh()->load('items');
}

beforeEach(function () {
    blanketTestUser();
});

describe('CRUD draf dan penomoran otomatis', function () {
    test('membuat draf dengan nomor otomatis BPA-YYYY-NNNN per perusahaan, daftar, detail, dan hapus draf', function () {
        $first = blanketTestCreateDraft();
        $year = now()->format('Y');

        expect($first->number)->toBe("BPA-{$year}-0001")
            ->and($first->status)->toBe(BlanketPurchaseAgreement::STATUS_DRAFT)
            ->and($first->ulid)->toHaveLength(26)
            ->and($first->items()->count())->toBe(1)
            ->and($first->committed_amount)->toBe('0.0000');

        $second = blanketTestCreateDraft(['number' => null]);
        expect($second->number)->toBe("BPA-{$year}-0002");

        getJson('/api/blanket-agreements?search=' . $first->number)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $first->ulid);

        getJson("/api/blanket-agreements/{$first->ulid}")
            ->assertOk()
            ->assertJsonPath('data.number', $first->number)
            ->assertJsonPath('data.items.0.contracted_qty', '10.0000')
            ->assertJsonPath('data.summary.remaining_qty', '10.0000')
            ->assertJsonPath('data.summary.remaining_max_amount', '10000000.0000');

        putJson("/api/blanket-agreements/{$first->ulid}", [
            'title' => 'Judul Diperbarui',
            'items' => [
                [
                    'product_id' => $first->items->first()->product_id,
                    'unit_id' => $first->items->first()->unit_id,
                    'description' => 'Kertas A4 80gsm Revisi',
                    'agreed_unit_price' => '55000.0000',
                    'contracted_qty' => '12.0000',
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.title', 'Judul Diperbarui')
            ->assertJsonPath('data.items.0.agreed_unit_price', '55000.0000')
            ->assertJsonPath('data.items.0.contracted_qty', '12.0000');

        deleteJson("/api/blanket-agreements/{$first->ulid}")->assertNoContent();
        expect(BlanketPurchaseAgreement::withTrashed()->whereKey($first->id)->exists())->toBeTrue()
            ->and(BlanketPurchaseAgreement::query()->whereKey($first->id)->exists())->toBeFalse();
    });

    test('nomor kustom unik per perusahaan dan id numerik ditolak karena route key ULID', function () {
        $companyA = blanketTestCompany();
        $companyB = Company::factory()->create();
        $branchB = blanketTestBranch($companyB);

        $first = blanketTestCreateDraft(['number' => 'BPA-KONTRAK-001']);
        expect($first->number)->toBe('BPA-KONTRAK-001');

        postJson('/api/blanket-agreements', blanketTestPayload(['number' => 'BPA-KONTRAK-001']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('number');

        blanketTestUser([], $companyB);
        $supplierB = blanketTestSupplier($branchB);
        $productB = blanketTestProduct($branchB);
        $unit = Unit::factory()->create();

        postJson('/api/blanket-agreements', [
            'supplier_id' => $supplierB->id,
            'number' => 'BPA-KONTRAK-001',
            'title' => 'Kontrak Perusahaan Lain',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'items' => [[
                'product_id' => $productB->id,
                'unit_id' => $unit->id,
                'description' => 'Item perusahaan lain',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ])->assertCreated();

        blanketTestUser([], $companyA);
        getJson("/api/blanket-agreements/{$first->id}")->assertNotFound();
        getJson('/api/blanket-agreements/' . strtolower((string) Str::ulid()))->assertNotFound();
    });

    test('update dan delete hanya diizinkan untuk draf', function () {
        $agreement = blanketTestActiveAgreement();

        putJson("/api/blanket-agreements/{$agreement->ulid}", ['title' => 'Tidak Boleh'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.not_draft');

        deleteJson("/api/blanket-agreements/{$agreement->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.not_draft');

        expect($agreement->fresh()->title)->not->toBe('Tidak Boleh')
            ->and(BlanketPurchaseAgreement::query()->whereKey($agreement->id)->exists())->toBeTrue();
    });
});

describe('aktivasi dan transisi status', function () {
    test('aktivasi draf dengan item mengubah status menjadi active', function () {
        $agreement = blanketTestCreateDraft();

        postJson("/api/blanket-agreements/{$agreement->ulid}/activate")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $fresh = $agreement->fresh();
        expect($fresh->status)->toBe(BlanketPurchaseAgreement::STATUS_ACTIVE)
            ->and($fresh->activated_at)->not->toBeNull();
    });

    test('aktivasi menolak draf tanpa item, periode terbalik, dan status non-draf', function () {
        $empty = blanketTestCreateDraft(['items' => []]);

        postJson("/api/blanket-agreements/{$empty->ulid}/activate")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.no_items');

        $supplier = blanketTestSupplier();
        $product = blanketTestProduct();
        $unit = Unit::factory()->create();
        $inverted = BlanketPurchaseAgreement::query()->create([
            'company_id' => blanketTestCompany()->id,
            'supplier_id' => $supplier->id,
            'number' => 'BPA-2027-9001',
            'title' => 'Periode Terbalik',
            'currency_code' => 'IDR',
            'start_date' => '2027-12-31',
            'end_date' => '2027-01-01',
            'committed_amount' => '0.0000',
            'status' => BlanketPurchaseAgreement::STATUS_DRAFT,
        ]);
        $inverted->items()->create([
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'description' => 'Item periode terbalik',
            'agreed_unit_price' => '1000.0000',
            'contracted_qty' => '1.0000',
            'released_qty' => '0.0000',
        ]);

        postJson("/api/blanket-agreements/{$inverted->ulid}/activate")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.invalid_period');

        $active = blanketTestActiveAgreement();
        postJson("/api/blanket-agreements/{$active->ulid}/activate")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.invalid_status');
    });
});

describe('release call-off dan batas kontrak', function () {
    test('release sebagian membuat draf Purchase Order dengan harga kontrak dan memperbarui tracking', function () {
        $agreement = blanketTestActiveAgreement();
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        $response = postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-06-15',
            'notes' => 'Release tahap pertama',
            'items' => [[
                'blanket_purchase_agreement_item_id' => $item->id,
                'quantity' => '4.0000',
            ]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.released_amount', '200000.0000')
            ->assertJsonPath('agreement.committed_amount', '200000.0000')
            ->assertJsonPath('agreement.status', 'active');

        $release = BlanketPurchaseAgreementRelease::query()->firstOrFail();
        $purchaseOrder = PurchaseOrder::query()->with('items')->firstOrFail();

        expect($release->released_amount)->toBe('200000.0000')
            ->and($release->purchase_order_id)->toBe($purchaseOrder->id)
            ->and($purchaseOrder->status)->toBe(PurchaseOrder::STATUS_DRAFT)
            ->and($purchaseOrder->supplier_id)->toBe($agreement->supplier_id)
            ->and($purchaseOrder->warehouse_id)->toBe($warehouse->id)
            ->and($purchaseOrder->order_date->toDateString())->toBe('2027-06-15')
            ->and($purchaseOrder->currency)->toBe('IDR')
            ->and($purchaseOrder->subtotal)->toBe('200000.00')
            ->and($purchaseOrder->grand_total)->toBe('200000.00')
            ->and($purchaseOrder->items)->toHaveCount(1);

        $poItem = $purchaseOrder->items->first();
        expect($poItem->product_id)->toBe($item->product_id)
            ->and($poItem->unit_id)->toBe($item->unit_id)
            ->and($poItem->quantity)->toBe('4.00')
            ->and($poItem->unit_price)->toBe('50000.00')
            ->and($poItem->line_total)->toBe('200000.00')
            ->and($poItem->tax_percent)->toBe('0.00');

        expect($item->fresh()->released_qty)->toBe('4.0000')
            ->and($agreement->fresh()->committed_amount)->toBe('200000.0000');

        getJson("/api/blanket-agreements/{$agreement->ulid}/releases")
            ->assertOk()
            ->assertJsonPath('data.0.purchase_order_ulid', $purchaseOrder->ulid)
            ->assertJsonPath('data.0.po_number', $purchaseOrder->po_number)
            ->assertJsonPath('data.0.released_amount', '200000.0000');
    });

    test('release parsial berulang menghabiskan seluruh kuantitas item dan otomatis menjadi exhausted', function () {
        $agreement = blanketTestActiveAgreement();
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '4']],
        ])->assertCreated();

        $second = postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-03-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '6']],
        ]);

        $second->assertCreated()
            ->assertJsonPath('agreement.status', 'exhausted')
            ->assertJsonPath('agreement.committed_amount', '500000.0000')
            ->assertJsonPath('data.released_amount', '300000.0000');

        expect($item->fresh()->released_qty)->toBe('10.0000')
            ->and(PurchaseOrder::query()->count())->toBe(2)
            ->and(BlanketPurchaseAgreementRelease::query()->count())->toBe(2);
    });

    test('release mencapai max_amount otomatis menjadi exhausted meskipun kuantitas item masih tersisa', function () {
        $agreement = blanketTestActiveAgreement([
            'max_amount' => '250000.0000',
            'items' => [[
                'product_id' => blanketTestProduct()->id,
                'unit_id' => Unit::factory()->create()->id,
                'description' => 'Item plafon',
                'agreed_unit_price' => '50000.0000',
                'contracted_qty' => '100.0000',
            ]],
        ]);
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '5']],
        ])->assertCreated()
            ->assertJsonPath('agreement.status', 'exhausted')
            ->assertJsonPath('agreement.committed_amount', '250000.0000');

        expect($item->fresh()->released_qty)->toBe('5.0000');
    });

    test('perhitungan release memakai BCMath tanpa pembulatan float', function () {
        $agreement = blanketTestActiveAgreement([
            'max_amount' => null,
            'items' => [[
                'product_id' => blanketTestProduct()->id,
                'unit_id' => Unit::factory()->create()->id,
                'description' => 'Item pecahan',
                'agreed_unit_price' => '333.3333',
                'contracted_qty' => '3.0000',
            ]],
        ]);
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '3']],
        ])->assertCreated()
            ->assertJsonPath('data.released_amount', '999.9999');

        $poItem = PurchaseOrderItem::query()->firstOrFail();
        expect($poItem->unit_price)->toBe('333.33')
            ->and($poItem->line_total)->toBe('999.99');
    });

    test('menolak release melebihi sisa kuantitas item dan melebihi sisa max_amount', function () {
        $agreement = blanketTestActiveAgreement([
            'max_amount' => '100000.0000',
        ]);
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '11']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.release_exceeds_item_qty');

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '3']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.release_exceeds_max_amount');

        expect(PurchaseOrder::query()->count())->toBe(0)
            ->and(BlanketPurchaseAgreementRelease::query()->count())->toBe(0)
            ->and($item->fresh()->released_qty)->toBe('0.0000')
            ->and($agreement->fresh()->committed_amount)->toBe('0.0000');
    });

    test('menolak release di luar periode dan release pada status non-active', function () {
        $agreement = blanketTestActiveAgreement();
        $item = $agreement->items->first();
        $warehouse = Warehouse::factory()->create();

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2026-12-31',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '1']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.release_outside_period');

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2028-01-01',
            'items' => [['blanket_purchase_agreement_item_id' => $item->id, 'quantity' => '1']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.release_outside_period');

        $draft = blanketTestCreateDraft();
        postJson("/api/blanket-agreements/{$draft->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $draft->items()->first()->id, 'quantity' => '1']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.invalid_status');
    });

    test('release menolak item yang bukan milik perjanjian', function () {
        $agreement = blanketTestActiveAgreement();
        $warehouse = Warehouse::factory()->create();
        $foreignItem = BlanketPurchaseAgreementItem::query()->create([
            'blanket_purchase_agreement_id' => blanketTestCreateDraft()->id,
            'product_id' => blanketTestProduct()->id,
            'unit_id' => Unit::factory()->create()->id,
            'description' => 'Item perjanjian lain',
            'agreed_unit_price' => '1000.0000',
            'contracted_qty' => '1.0000',
            'released_qty' => '0.0000',
        ]);

        postJson("/api/blanket-agreements/{$agreement->ulid}/release", [
            'warehouse_id' => $warehouse->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $foreignItem->id, 'quantity' => '1']],
        ])->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.item_not_found');
    });
});

describe('penutupan dan transisi ilegal', function () {
    test('close mengubah active/exhausted/expired menjadi closed dan menolak draft/closed', function () {
        $draft = blanketTestCreateDraft();
        postJson("/api/blanket-agreements/{$draft->ulid}/close", ['reason' => 'Batal'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.invalid_status');

        $agreement = blanketTestActiveAgreement();
        postJson("/api/blanket-agreements/{$agreement->ulid}/close", ['reason' => 'Kesepakatan diakhiri lebih awal'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.close_reason', 'Kesepakatan diakhiri lebih awal');

        expect($agreement->fresh()->closed_at)->not->toBeNull();

        postJson("/api/blanket-agreements/{$agreement->ulid}/close", ['reason' => 'Tutup lagi'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'blanket_agreement.invalid_status');

        $exhausted = blanketTestActiveAgreement();
        $exhausted->forceFill(['status' => BlanketPurchaseAgreement::STATUS_EXHAUSTED])->save();
        postJson("/api/blanket-agreements/{$exhausted->ulid}/close", ['reason' => 'Selesai'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $expired = blanketTestActiveAgreement();
        $expired->forceFill(['status' => BlanketPurchaseAgreement::STATUS_EXPIRED])->save();
        postJson("/api/blanket-agreements/{$expired->ulid}/close", ['reason' => 'Kedaluwarsa'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
    });
});

describe('isolasi perusahaan, cabang, dan izin', function () {
    test('record perusahaan lain tidak terlihat dan ditolak 403 tanpa mutasi', function () {
        $companyA = blanketTestCompany();
        $companyB = Company::factory()->create();
        $branchB = blanketTestBranch($companyB);
        $supplierB = blanketTestSupplier($branchB);
        $productB = blanketTestProduct($branchB);
        $unit = Unit::factory()->create();

        $foreign = BlanketPurchaseAgreement::query()->create([
            'company_id' => $companyB->id,
            'branch_id' => $branchB->id,
            'supplier_id' => $supplierB->id,
            'number' => 'BPA-2027-9002',
            'title' => 'Perjanjian Perusahaan Lain',
            'currency_code' => 'IDR',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'committed_amount' => '0.0000',
            'status' => BlanketPurchaseAgreement::STATUS_DRAFT,
        ]);
        $foreign->items()->create([
            'product_id' => $productB->id,
            'unit_id' => $unit->id,
            'description' => 'Item asing',
            'agreed_unit_price' => '1000.0000',
            'contracted_qty' => '1.0000',
            'released_qty' => '0.0000',
        ]);

        blanketTestUser([], $companyA);

        $ids = collect(getJson('/api/blanket-agreements?per_page=100')->assertOk()->json('data'))
            ->pluck('ulid')
            ->all();
        expect($ids)->not->toContain($foreign->ulid);

        getJson("/api/blanket-agreements/{$foreign->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/blanket-agreements/{$foreign->ulid}", ['title' => 'Diubah'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/blanket-agreements/{$foreign->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($foreign->fresh()->title)->toBe('Perjanjian Perusahaan Lain')
            ->and(BlanketPurchaseAgreement::query()->whereKey($foreign->id)->exists())->toBeTrue();
    });

    test('payload dengan FK perusahaan lain ditolak 403 sebelum validasi (anti-oracle)', function () {
        $companyA = blanketTestCompany();
        $companyB = Company::factory()->create();
        $branchB = blanketTestBranch($companyB);
        $supplierB = blanketTestSupplier($branchB);
        $productB = blanketTestProduct($branchB);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);

        blanketTestUser([], $companyA);

        postJson('/api/blanket-agreements', ['supplier_id' => $supplierB->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/blanket-agreements', ['branch_id' => $branchB->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/blanket-agreements', ['warehouse_id' => $warehouseB->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/blanket-agreements', [
            'items' => [['product_id' => $productB->id]],
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        $own = blanketTestActiveAgreement();
        postJson("/api/blanket-agreements/{$own->ulid}/release", [
            'warehouse_id' => $warehouseB->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $own->items->first()->id, 'quantity' => '1']],
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test('pengguna cabang hanya melihat cabangnya dan gudang cabang lain ditolak', function () {
        $company = blanketTestCompany();
        $branchA = blanketTestBranch($company);
        $branchB = blanketTestBranch($company);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);

        $user = CreatesBranchScopedUser::make($branchA->id, blanketTestPermissions());
        Sanctum::actingAs($user, ['*']);

        $own = blanketTestActiveAgreement([
            'branch_id' => $branchA->id,
            'supplier_id' => blanketTestSupplier($branchA)->id,
            'items' => [[
                'product_id' => blanketTestProduct($branchA)->id,
                'unit_id' => Unit::factory()->create()->id,
                'description' => 'Item cabang sendiri',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ]);

        $otherBranchSupplier = blanketTestSupplier($branchB);
        $otherBranchProduct = blanketTestProduct($branchB);
        $other = BlanketPurchaseAgreement::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branchB->id,
            'supplier_id' => $otherBranchSupplier->id,
            'number' => 'BPA-2027-9003',
            'title' => 'Perjanjian Cabang Lain',
            'currency_code' => 'IDR',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'committed_amount' => '0.0000',
            'status' => BlanketPurchaseAgreement::STATUS_DRAFT,
        ]);
        $other->items()->create([
            'product_id' => $otherBranchProduct->id,
            'unit_id' => Unit::factory()->create()->id,
            'description' => 'Item cabang lain',
            'agreed_unit_price' => '1000.0000',
            'contracted_qty' => '1.0000',
            'released_qty' => '0.0000',
        ]);

        $ids = collect(getJson('/api/blanket-agreements?per_page=100')->assertOk()->json('data'))
            ->pluck('ulid')
            ->all();
        expect($ids)->toContain($own->ulid)
            ->and($ids)->not->toContain($other->ulid);

        getJson("/api/blanket-agreements/{$other->ulid}")->assertNotFound();
        putJson("/api/blanket-agreements/{$other->ulid}", ['title' => 'Diubah'])->assertNotFound();
        deleteJson("/api/blanket-agreements/{$other->ulid}")->assertNotFound();

        $created = postJson('/api/blanket-agreements', blanketTestPayload([
            'branch_id' => $branchB->id,
            'supplier_id' => blanketTestSupplier($branchA)->id,
            'items' => [[
                'product_id' => blanketTestProduct($branchA)->id,
                'unit_id' => Unit::factory()->create()->id,
                'description' => 'Item cabang sendiri',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ]))->assertCreated();
        expect((int) $created->json('data.branch_id'))->toBe($branchA->id);

        postJson("/api/blanket-agreements/{$own->ulid}/release", [
            'warehouse_id' => $warehouseB->id,
            'release_date' => '2027-02-01',
            'items' => [['blanket_purchase_agreement_item_id' => $own->items->first()->id, 'quantity' => '1']],
        ])->assertForbidden();

        expect(PurchaseOrder::query()->count())->toBe(0)
            ->and(BlanketPurchaseAgreementRelease::query()->count())->toBe(0);
    });

    test('pengguna cabang menolak pemasok dan produk cabang lain serta mengizinkan baris tanpa cabang', function () {
        $company = blanketTestCompany();
        $branchA = blanketTestBranch($company);
        $branchB = blanketTestBranch($company);
        $user = CreatesBranchScopedUser::make($branchA->id, blanketTestPermissions());
        Sanctum::actingAs($user, ['*']);

        $supplierB = blanketTestSupplier($branchB);
        $productB = blanketTestProduct($branchB);
        $unit = Unit::factory()->create();

        postJson('/api/blanket-agreements', blanketTestPayload([
            'supplier_id' => $supplierB->id,
            'items' => [[
                'product_id' => blanketTestProduct($branchA)->id,
                'unit_id' => $unit->id,
                'description' => 'Produk cabang sendiri',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/blanket-agreements', blanketTestPayload([
            'supplier_id' => blanketTestSupplier($branchA)->id,
            'items' => [[
                'product_id' => $productB->id,
                'unit_id' => $unit->id,
                'description' => 'Produk cabang lain',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(BlanketPurchaseAgreement::query()->count())->toBe(0);

        $own = blanketTestActiveAgreement([
            'branch_id' => $branchA->id,
            'supplier_id' => blanketTestSupplier($branchA)->id,
            'items' => [[
                'product_id' => blanketTestProduct($branchA)->id,
                'unit_id' => $unit->id,
                'description' => 'Item cabang sendiri',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '2.0000',
            ]],
        ]);

        putJson("/api/blanket-agreements/{$own->ulid}", [
            'supplier_id' => $supplierB->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        putJson("/api/blanket-agreements/{$own->ulid}", [
            'items' => [[
                'product_id' => $productB->id,
                'unit_id' => $unit->id,
                'description' => 'Item cabang lain',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $supplierGlobal = Supplier::factory()->create(['company_id' => $company->id, 'branch_id' => null]);
        $productGlobal = Product::factory()->create(['company_id' => $company->id, 'branch_id' => null]);

        postJson('/api/blanket-agreements', blanketTestPayload([
            'supplier_id' => $supplierGlobal->id,
            'items' => [[
                'product_id' => $productGlobal->id,
                'unit_id' => $unit->id,
                'description' => 'Item tanpa cabang',
                'agreed_unit_price' => '1000.0000',
                'contracted_qty' => '1.0000',
            ]],
        ]))->assertCreated();
    });

    test('permission wajib untuk melihat dan setiap aksi', function () {
        $company = blanketTestCompany();
        $noPermission = createCompanyUser($company, []);
        Sanctum::actingAs($noPermission, ['*']);

        getJson('/api/blanket-agreements')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        $viewer = createCompanyUser($company, ['blanket_agreement']);
        Sanctum::actingAs($viewer, ['*']);

        getJson('/api/blanket-agreements')->assertOk();
        postJson('/api/blanket-agreements', blanketTestPayload())
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        $creator = createCompanyUser($company, ['blanket_agreement', 'blanket_agreement.create']);
        Sanctum::actingAs($creator, ['*']);
        $agreement = blanketTestCreateDraft();

        postJson("/api/blanket-agreements/{$agreement->ulid}/activate")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');
    });
});
