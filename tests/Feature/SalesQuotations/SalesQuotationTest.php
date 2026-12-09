<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DocumentSequence;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesQuotation;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-quotations');

/**
 * Pengguna dengan izin induk `sales_quotation` (syarat grup rute) plus izin yang DIBERIKAN.
 * Tidak ada izin aksi tambahan diam-diam, agar tes izin (mis. approve) menguji gerbang sebenarnya.
 *
 * @param  list<string>  $actions  izin aksi, mis. ['sales_quotation.edit']
 */
function sqUser(?Branch $branch, array $actions = []): User
{
    return CreatesBranchScopedUser::make($branch?->id, ['sales_quotation'], $actions);
}

/**
 * Definisi nomor `sales_quotation` (prefix SQ, padding 6) untuk tes yang butuh baris itu
 * sebelum request. Migrasi TIDAK menanamnya; baris ini dibuat idempoten di sini, sama dengan
 * default yang dibuat StoreSalesQuotationAction bila belum ada.
 */
function sqDefinition(): DocumentSequence
{
    return DocumentSequence::query()->firstOrCreate(
        [
            'company_id' => DocumentSequence::DEFAULT_COMPANY_ID,
            'branch_id' => null,
            'document_type' => 'sales_quotation',
            'period_key' => DocumentSequence::PERIOD_ALL,
        ],
        [
            'prefix' => 'SQ',
            'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
            'reset_policy' => 'yearly',
            'padding' => 6,
            'last_number' => 0,
            'is_active' => true,
        ],
    );
}

/**
 * Payload minimal penawaran valid untuk cabang tertentu.
 *
 * @return array<string, mixed>
 */
function sqPayload(Branch $branch, array $overrides = []): array
{
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    return array_merge([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'quotation_date' => Carbon::today()->toDateString(),
        'valid_until' => Carbon::today()->addDays(30)->toDateString(),
        'items' => [
            [
                'item_type' => 'service',
                'description' => 'Jasa instalasi',
                'quantity' => 2,
                'unit_price' => 100000,
            ],
        ],
    ], $overrides);
}

test('pembuatan penawaran menghasilkan nomor otomatis dari GenerateDocumentNumberAction', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $response = postJson('/api/sales-quotations', sqPayload($branch))->assertCreated();

    $number = $response->json('data.quotation_number');
    expect($number)->toStartWith('SQ-' . Carbon::today()->format('Y') . '-')
        ->and($number)->toMatch('/^SQ-\d{4}-\d{6}$/');
});

test('penawaran dibuat dengan ulid publik dan dibaca lewat ulid, bukan id', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create', 'sales_quotation']));

    $created = postJson('/api/sales-quotations', sqPayload($branch))->assertCreated();
    $ulid = $created->json('data.ulid');
    $id = $created->json('data.id');

    expect($ulid)->toHaveLength(26);

    getJson("/api/sales-quotations/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);

    // Fallback id numerik hanya aktif bila config ulid.numeric_route_fallback menyala (masa transisi).
    config(['ulid.numeric_route_fallback' => false]);
    getJson("/api/sales-quotations/{$id}")->assertNotFound();
});

test('harga baris otomatis diisi dari ResolveProductPriceAction saat unit_price kosong', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => 5000]);
    ProductPrice::factory()->create([
        'product_id' => $product->id,
        'customer_category_id' => null,
        'branch_id' => null,
        'price' => 7500,
        'min_qty' => 1,
        'currency' => 'IDR',
        'effective_from' => Carbon::today()->subDay()->toDateString(),
        'effective_until' => null,
        'is_active' => true,
        'priority' => 0,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $product->id,
            'quantity' => 2,
        ]],
    ]);

    $response = postJson('/api/sales-quotations', $payload)->assertCreated();

    $item = $response->json('data.items.0');
    expect($item['price_source'])->toBe('price_list')
        ->and((float) $item['unit_price'])->toBe(7500.0)
        ->and((float) $response->json('data.subtotal'))->toBe(15000.0);
});

test('baris jasa non-stok tanpa product_id diterima bila deskripsi terisi', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'non_stock',
            'description' => 'Biaya konsultasi',
            'quantity' => 1,
            'unit_price' => 250000,
        ]],
    ]);

    $response = postJson('/api/sales-quotations', $payload)->assertCreated();

    expect($response->json('data.items.0.product_id'))->toBeNull()
        ->and($response->json('data.items.0.item_type'))->toBe('non_stock')
        ->and((float) $response->json('data.grand_total'))->toBe(250000.0);
});

test('baris tanpa product_id dan tanpa deskripsi ditolak', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'quantity' => 1,
            'unit_price' => 1000,
        ]],
    ]);

    postJson('/api/sales-quotations', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors(['items.0.description']);
});

test('pajak baris memakai tarif dari tax_rules, bukan konstanta kode', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    $rule = TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa pemeliharaan',
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $response = postJson('/api/sales-quotations', $payload)->assertCreated();

    $item = $response->json('data.items.0');
    expect((int) $item['tax_rule_id'])->toBe($rule->id)
        ->and((float) $item['tax_percent'])->toBe(11.0)
        ->and((float) $item['tax_amount'])->toBe(110000.0)
        ->and((float) $response->json('data.grand_total'))->toBe(1110000.0);
});

test('valid_until sebelum quotation_date ditolak dengan 422', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'quotation_date' => '2026-12-10',
        'valid_until' => '2026-12-01',
    ]);

    postJson('/api/sales-quotations', $payload)->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_until']);
});

test('mata uang selain IDR ditolak', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    postJson('/api/sales-quotations', sqPayload($branch, ['currency' => 'USD']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency']);
});

test('transisi draft ke sent berjalan dan transisi tidak sah ditolak', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    // draft -> sent melewati persetujuan, jadi memerlukan izin approve (#1180).
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit', 'sales_quotation.approve']));

    $quotation = SalesQuotation::factory()->create(['branch_id' => $branch->id, 'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id]);

    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'sent'])
        ->assertOk()
        ->assertJsonPath('data.status', 'sent');

    // sent -> converted tidak ada di peta transisi.
    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'converted'])
        ->assertUnprocessable();
});

test('persetujuan memerlukan izin sales_quotation.approve', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create(['branch_id' => $branch->id, 'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id]);

    // Tanpa izin approve: 403.
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit']));
    postJson("/api/sales-quotations/{$quotation->ulid}/approve")->assertForbidden();
    expect($quotation->refresh()->status)->toBe('draft');

    // Dengan izin approve: 200.
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.approve']));
    postJson("/api/sales-quotations/{$quotation->ulid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');
});

test('user ber-scope cabang tidak melihat penawaran cabang lain (404, tanpa kebocoran keberadaan)', function () {
    sqDefinition();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $otherQuotation = SalesQuotation::factory()->create([
        'branch_id' => $branchB->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branchB->id])->id,
    ]);

    // Izin edit/delete diberikan agar gerbang cabang (bukan gerbang izin) yang diuji.
    Sanctum::actingAs(sqUser($branchA, ['sales_quotation.edit', 'sales_quotation.delete']));

    getJson("/api/sales-quotations/{$otherQuotation->ulid}")->assertNotFound();
    putJson("/api/sales-quotations/{$otherQuotation->ulid}", ['notes' => 'x'])->assertNotFound();
    deleteJson("/api/sales-quotations/{$otherQuotation->ulid}")->assertNotFound();
});

test('user ber-scope cabang ditolak bila payload membuat penawaran di cabang lain', function () {
    sqDefinition();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branchA, ['sales_quotation.create']));

    postJson('/api/sales-quotations', sqPayload($branchB))->assertForbidden();
});

test('penghapusan hanya untuk draft; penawaran non-draft ditolak 422', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.delete']));
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    $draft = SalesQuotation::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
    deleteJson("/api/sales-quotations/{$draft->ulid}")->assertNoContent();

    $sent = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'status' => 'sent',
    ]);
    deleteJson("/api/sales-quotations/{$sent->ulid}")->assertUnprocessable();
});

test('daftar penawaran menyaring status dan hanya menampilkan cabang yang diizinkan', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation']));

    $mine = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'status' => 'sent',
    ]);
    SalesQuotation::factory()->create([
        'branch_id' => $other->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $other->id])->id,
        'status' => 'sent',
    ]);

    $ulids = collect(getJson('/api/sales-quotations?status=sent')->assertOk()->json('data'))->pluck('ulid');

    expect($ulids->all())->toBe([$mine->ulid]);
});

test('migrasi izin sales_quotation dapat di-down lalu up kembali tanpa menyentuh parent yang masih punya anak', function () {
    $migration = require database_path('migrations/2026_12_10_000021_add_sales_quotation_permissions.php');

    $migration->up();
    expect(Permission::query()->where('name', 'sales_quotation')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'sales_quotation.convert')->exists())->toBeTrue();

    $migration->down();
    expect(Permission::query()->where('name', 'sales_quotation.approve')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'sales_quotation')->exists())->toBeFalse();

    $migration->up();
    expect(Permission::query()->where('name', 'sales_quotation.create')->exists())->toBeTrue();

    // Idempoten: up berulang tidak membuat duplikat.
    $migration->up();
    expect(Permission::query()->where('name', 'sales_quotation.create')->count())->toBe(1);
});

test('kolom ulid menjadi route key model penawaran', function () {
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => Branch::factory()->create()->id,
        'customer_id' => Customer::factory()->create()->id,
    ]);

    expect($quotation->getRouteKeyName())->toBe('ulid')
        ->and($quotation->ulid)->toHaveLength(26);
});

test('membuat penawaran tanpa quotation_number di DB tanpa baris sequence menghasilkan SQ-YYYY-000001', function () {
    // DB fresh: tidak ada baris document_sequences untuk sales_quotation (migrasi tidak menanamnya).
    DocumentSequence::query()->where('document_type', 'sales_quotation')->delete();

    $branch = Branch::factory()->create();
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $response = postJson('/api/sales-quotations', sqPayload($branch))->assertCreated();

    $expected = 'SQ-' . Carbon::today()->format('Y') . '-000001';
    expect($response->json('data.quotation_number'))->toBe($expected);

    $definition = DocumentSequence::query()
        ->where('company_id', DocumentSequence::DEFAULT_COMPANY_ID)
        ->whereNull('branch_id')
        ->where('document_type', 'sales_quotation')
        ->where('period_key', DocumentSequence::PERIOD_ALL)
        ->first();

    expect($definition)->not->toBeNull()
        ->and($definition->prefix)->toBe('SQ')
        ->and($definition->format_pattern)->toBe('{PREFIX}-{YYYY}-{SEQ}')
        ->and($definition->reset_policy)->toBe('yearly')
        ->and($definition->padding)->toBe(6)
        ->and($definition->is_active)->toBeTrue();
});

test('migrasi tidak menanam baris document_sequences sales_quotation', function () {
    expect(DocumentSequence::query()->where('document_type', 'sales_quotation')->exists())->toBeFalse();
});

test('definisi sequence sales_quotation milik admin tidak ditimpa saat membuat penawaran', function () {
    $branch = Branch::factory()->create();
    DocumentSequence::query()->create([
        'company_id' => DocumentSequence::DEFAULT_COMPANY_ID,
        'branch_id' => null,
        'document_type' => 'sales_quotation',
        'prefix' => 'QTN',
        'format_pattern' => '{PREFIX}/{YYYY}/{SEQ}',
        'period_key' => DocumentSequence::PERIOD_ALL,
        'reset_policy' => 'yearly',
        'padding' => 4,
        'last_number' => 0,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $number = postJson('/api/sales-quotations', sqPayload($branch))->assertCreated()->json('data.quotation_number');

    // Hanya definisi (period_key = ALL) yang dihitung; baris counter periode (period_key = tahun) wajar ada.
    $definitions = DocumentSequence::query()
        ->where('document_type', 'sales_quotation')
        ->where('period_key', DocumentSequence::PERIOD_ALL)
        ->get();

    expect($number)->toStartWith('QTN/' . Carbon::today()->format('Y') . '/0001')
        ->and($definitions)->toHaveCount(1)
        ->and($definitions->first()->prefix)->toBe('QTN')
        ->and(DocumentSequence::query()->where('document_type', 'sales_quotation')->where('prefix', 'SQ')->exists())->toBeFalse();
});

test('transition tidak dapat menyetujui penawaran walau user punya sales_quotation.edit tanpa approve', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create(['branch_id' => $branch->id, 'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit']));

    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'approved'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    expect($quotation->refresh()->status)->toBe('draft');
});

test('transisi draft ke approved lewat transition tetap ditolak walau user punya izin approve', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create(['branch_id' => $branch->id, 'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit', 'sales_quotation.approve']));

    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'approved'])
        ->assertUnprocessable();

    expect($quotation->refresh()->status)->toBe('draft');
});

test('update parsial dengan valid_until mundur dari quotation_date tersimpan ditolak 422', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'quotation_date' => '2026-12-10',
        'valid_until' => '2026-12-31',
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit']));

    putJson("/api/sales-quotations/{$quotation->ulid}", ['quotation_date' => '2027-01-15'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_until']);

    putJson("/api/sales-quotations/{$quotation->ulid}", ['valid_until' => '2026-12-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['valid_until']);
});

test('update parsial dapat mengosongkan notes dan valid_until dengan null eksplisit', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'quotation_date' => '2026-12-10',
        'valid_until' => '2026-12-31',
        'notes' => 'Catatan awal',
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit']));

    putJson("/api/sales-quotations/{$quotation->ulid}", ['notes' => null, 'valid_until' => null])
        ->assertOk()
        ->assertJsonPath('data.notes', null)
        ->assertJsonPath('data.valid_until', null);

    $quotation->refresh();
    expect($quotation->notes)->toBeNull()
        ->and($quotation->valid_until)->toBeNull();
});

test('quotation_number duplikat ditolak 422 saat membuat dan saat memperbarui', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $existing = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'quotation_number' => 'SQ-2026-000901',
    ]);
    $other = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'quotation_number' => 'SQ-2026-000902',
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create', 'sales_quotation.edit']));

    postJson('/api/sales-quotations', sqPayload($branch, ['quotation_number' => 'SQ-2026-000901']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quotation_number']);

    putJson("/api/sales-quotations/{$other->ulid}", ['quotation_number' => $existing->quotation_number])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quotation_number']);
});

test('DPP Nilai Lain memakai dpp_multiplier 11/12 pada pajak eksklusif', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa konstruksi',
            'quantity' => 1,
            'unit_price' => 1200000,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $item = postJson('/api/sales-quotations', $payload)->assertCreated()->json('data.items.0');

    // DPP = 1.200.000 x 11/12 = 1.100.000; PPN 12% = 132.000; total = 1.332.000.
    expect((float) $item['tax_percent'])->toBe(12.0)
        ->and((float) $item['tax_amount'])->toBe(132000.0)
        ->and((float) $item['line_total'])->toBe(1332000.0);
});

test('harga price list berstatus is_tax_inclusive tidak dikenai pajak ganda', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => 1110000]);
    ProductPrice::factory()->create([
        'product_id' => $product->id,
        'customer_category_id' => null,
        'branch_id' => null,
        'price' => 1110000,
        'min_qty' => 1,
        'currency' => 'IDR',
        'effective_from' => Carbon::today()->subDay()->toDateString(),
        'effective_until' => null,
        'is_active' => true,
        'is_tax_inclusive' => true,
        'priority' => 0,
    ]);
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $product->id,
            'quantity' => 1,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $item = postJson('/api/sales-quotations', $payload)->assertCreated()->json('data.items.0');

    expect($item['is_tax_inclusive'])->toBeTrue()
        ->and((float) $item['line_total'])->toBe(1110000.0)
        ->and((float) $item['tax_amount'])->toBe(110000.0);
});

test('grup komposit PPN dan PPh 23 hanya memakai aturan PPN untuk line_total', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'pph_23',
        'rate_percent' => 2,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => true,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa pemasangan',
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $item = postJson('/api/sales-quotations', $payload)->assertCreated()->json('data.items.0');

    expect((float) $item['tax_percent'])->toBe(11.0)
        ->and((float) $item['tax_amount'])->toBe(110000.0)
        ->and((float) $item['line_total'])->toBe(1110000.0);
});

test('harga price list inklusif dari payload UI (unit_price + price_source) tidak dipajaki dua kali', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    $product = Product::factory()->create(['selling_price' => 1000000]);
    ProductPrice::factory()->create([
        'product_id' => $product->id,
        'branch_id' => null,
        'customer_category_id' => null,
        'price' => 1110000,
        'min_qty' => 1,
        'is_tax_inclusive' => true,
        'is_active' => true,
        'currency' => 'IDR',
        'effective_from' => Carbon::today()->subMonth()->toDateString(),
        'effective_until' => null,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 1110000,
            'price_source' => 'price_list',
            'tax_group_id' => $group->id,
        ]],
    ]);

    $response = postJson('/api/sales-quotations', $payload)->assertCreated();
    $item = $response->json('data.items.0');

    expect((bool) $item['is_tax_inclusive'])->toBeTrue()
        ->and((float) $item['tax_amount'])->toBe(110000.0)
        ->and((float) $item['line_total'])->toBe(1110000.0)
        ->and((float) $response->json('data.grand_total'))->toBe(1110000.0);
});

test('flag is_tax_inclusive eksplisit dari klien dihormati saat harga manual', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa inklusif',
            'quantity' => 1,
            'unit_price' => 1110000,
            'price_source' => 'manual_override',
            'is_tax_inclusive' => true,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $item = postJson('/api/sales-quotations', $payload)->assertCreated()->json('data.items.0');

    expect((float) $item['tax_amount'])->toBe(110000.0)
        ->and((float) $item['line_total'])->toBe(1110000.0);
});

test('presisi DPP nilai lain menjaga pajak 11.000,00 (bukan 10.999,99)', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'dpp_basis_type' => 'dpp_nilai_lain',
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => Carbon::today()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.create']));

    $payload = sqPayload($branch, [
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa DPP nilai lain',
            'quantity' => 1,
            'unit_price' => 100000,
            'tax_group_id' => $group->id,
        ]],
    ]);

    $item = postJson('/api/sales-quotations', $payload)->assertCreated()->json('data.items.0');

    expect((float) $item['tax_amount'])->toBe(11000.0);
});

test('user cabang A mendapat 404 (bukan 422) saat PUT payload tidak valid ke penawaran cabang B', function () {
    sqDefinition();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $otherQuotation = SalesQuotation::factory()->create([
        'branch_id' => $branchB->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branchB->id])->id,
        'quotation_date' => Carbon::today()->toDateString(),
        'status' => SalesQuotation::STATUS_DRAFT,
    ]);
    Sanctum::actingAs(sqUser($branchA, ['sales_quotation.edit']));

    putJson("/api/sales-quotations/{$otherQuotation->ulid}", [
        'valid_until' => '1900-01-01',
        'items' => [],
    ])->assertNotFound();
});

test('transisi ke cancelled diizinkan dari draft, approved, dan sent', function (string $from) {
    sqDefinition();
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'status' => $from,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit', 'sales_quotation']));

    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
})->with(['draft', 'approved', 'sent']);

test('transisi dari status terminal cancelled ditolak 422', function () {
    sqDefinition();
    $branch = Branch::factory()->create();
    $quotation = SalesQuotation::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'status' => SalesQuotation::STATUS_CANCELLED,
    ]);
    Sanctum::actingAs(sqUser($branch, ['sales_quotation.edit', 'sales_quotation']));

    postJson("/api/sales-quotations/{$quotation->ulid}/transition", ['status' => 'sent'])
        ->assertUnprocessable();
});
