<?php

use App\Actions\Products\GenerateProductVariantsAction;
use App\Domain\Products\ProductVariantMatrix;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ProductVariantGroup;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Unit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('products');

beforeEach(function () {
    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    Sanctum::actingAs(createCompanyUser($this->company, [
        'product', 'product.create', 'product.edit', 'product.delete',
        'purchase_order', 'purchase_order.edit', 'goods_receipt', 'goods_receipt.create',
    ]));
});

/**
 * @param  array<string, mixed>  $attributes
 */
function variantSource(array $attributes = []): Product
{
    return Product::factory()->create([
        'code' => 'KAOS', 'name' => 'Kaos Polos', 'type' => 'purchased_good', 'status' => 'active', 'branch_id' => null, ...$attributes,
    ])->refresh();
}

/**
 * Kaos ukuran S/M dan warna Hitam/Putih; produk asal adalah S / Hitam.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function variantPayload(array $overrides = []): array
{
    return [
        'options' => [['name' => 'Ukuran', 'values' => ['S', 'M']], ['name' => 'Warna', 'values' => ['Hitam', 'Putih']]],
        'source_values' => ['S', 'Hitam'],
        'variants' => [['values' => ['S', 'Putih']], ['values' => ['M', 'Hitam']], ['values' => ['M', 'Putih']]],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function generateVariants(Product $source, array $overrides = []): TestResponse
{
    return postJson("/api/products/{$source->ulid}/variants", variantPayload($overrides));
}

/**
 * @param  list<string>  $values
 */
function variantWith(array $values): Product
{
    return Product::query()->where('variant_key', ProductVariantMatrix::key($values))->sole();
}

it('membuat produk baru untuk kombinasi yang dipilih tanpa mengubah produk asal', function () {
    $source = variantSource();
    $before = $source->getAttributes();

    generateVariants($source)
        ->assertCreated()
        ->assertJsonPath('meta.created_count', 3)
        ->assertJsonPath('data.ulid', $source->ulid)
        ->assertJsonPath('data.variant_combination', [['option' => 'Ukuran', 'value' => 'S'], ['option' => 'Warna', 'value' => 'Hitam']])
        ->assertJsonPath('data.variants.*.name', ['Kaos Polos - S / Putih', 'Kaos Polos - M / Hitam', 'Kaos Polos - M / Putih'])
        ->assertJsonPath('data.variants.*.code', ['KAOS-S-PUT', 'KAOS-M-HIT', 'KAOS-M-PUT']);

    $ignored = array_flip(['variant_group_id', 'variant_values', 'variant_key', 'updated_at']);
    expect(array_diff_key($source->fresh()->getAttributes(), $ignored))->toBe(array_diff_key($before, $ignored))
        ->and(ProductVariantGroup::query()->sole()->company_id)->toBe($this->company->id);
});

it('menyalin data produk asal tetapi tidak harga khusus dan stoknya', function () {
    $box = Unit::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $source = variantSource([
        'description' => 'Katun 30s', 'cost' => '35000.50', 'selling_price' => '60000.00', 'billing_model' => 'both', 'status' => 'inactive',
        'weight_kg' => '0.2500', 'volume_m3' => '0.001500', 'tracking_mode' => 'lot', 'picking_strategy' => 'fefo', 'shelf_life_days' => 365,
        'notes' => 'Simpan di rak kering', 'branch_id' => $branch->id,
    ]);
    $source->unitConversions()->create(['unit_id' => $box->id, 'factor' => '12']);
    ProductPrice::factory()->create(['product_id' => $source->id]);
    $material = CustomFieldDefinition::factory()->create(['company_id' => $this->company->id, 'entity' => 'products', 'code' => 'bahan']);
    $tags = CustomFieldDefinition::factory()->create([
        'company_id' => $this->company->id, 'entity' => 'products', 'code' => 'label', 'type' => 'multi_select',
        'options' => ['values' => ['Baru', 'Promo']], 'is_active' => false,
    ]);
    CustomFieldValue::query()->create(['custom_field_definition_id' => $material->id, 'entity' => 'products', 'entity_id' => $source->id, 'value_text' => 'Katun']);
    CustomFieldValue::query()->create(['custom_field_definition_id' => $tags->id, 'entity' => 'products', 'entity_id' => $source->id, 'value_json' => ['Baru', 'Promo']]);

    generateVariants($source)->assertCreated();
    $variant = variantWith(['M', 'Putih']);

    $copied = [
        'company_id', 'branch_id', 'description', 'type', 'product_category_id', 'unit_id', 'cost', 'selling_price', 'weight_kg', 'volume_m3',
        'billing_model', 'tracking_mode', 'picking_strategy', 'shelf_life_days', 'status', 'notes',
    ];
    expect($variant->only($copied))->toBe($source->only($copied))
        ->and($variant->ulid)->not->toBe($source->ulid)
        ->and($variant->unitConversions()->get(['unit_id', 'factor'])->toArray())->toBe([['unit_id' => $box->id, 'factor' => '12.0000']])
        ->and($variant->prices()->count())->toBe(0)
        ->and(CustomFieldValue::query()->where('entity', 'products')->where('entity_id', $variant->id)->orderBy('id')->get()
            ->map(fn (CustomFieldValue $value) => $value->value_text ?? $value->value_json)->all())->toBe(['Katun', ['Baru', 'Promo']]);

    getJson("/api/products/{$variant->ulid}")->assertOk()->assertJsonPath('data.custom_fields.bahan', 'Katun');
});

it('tidak menggandakan varian saat permintaan yang sama dikirim ulang', function () {
    $source = variantSource();
    $withCodes = ['variants' => [['values' => ['S', 'Putih'], 'code' => 'KAOS-SP'], ['values' => ['M', 'Putih'], 'code' => 'KAOS-MP']]];

    generateVariants($source, $withCodes)->assertCreated();
    generateVariants($source, $withCodes)->assertOk()->assertJsonPath('meta.created_count', 0)->assertJsonCount(2, 'data.variants');

    // Permintaan bersamaan membawa data produk dari sebelum grup dibuat; setelah menunggu kunci, data terbaru yang dipakai.
    $stale = $source->replicate()->setRawAttributes($source->getAttributes(), true);
    expect($stale->variant_group_id)->toBeNull()
        ->and(app(GenerateProductVariantsAction::class)->create($stale, variantPayload($withCodes)))->toBe(0)
        ->and(Product::query()->count())->toBe(3)
        ->and(ProductVariantGroup::query()->count())->toBe(1);
});

it('menolak kombinasi ganda sampai di tingkat database', function () {
    $source = variantSource();

    generateVariants($source, ['variants' => [['values' => ['M', 'Putih']], ['values' => ['m', 'PUTIH']]]])
        ->assertStatus(422)->assertJsonValidationErrors('variants.1.values');
    expect(Product::query()->count())->toBe(1);

    generateVariants($source)->assertCreated();
    $variant = variantWith(['M', 'Putih']);

    expect(fn () => Product::factory()->make()->forceFill($variant->only(['variant_group_id', 'variant_values', 'variant_key']))->save())
        ->toThrow(UniqueConstraintViolationException::class, 'products_variant_combination_unique');
});

it('menambah nilai baru dari varian mana pun dan hanya membuat kombinasi yang belum ada', function () {
    $source = variantSource();
    generateVariants($source)->assertCreated();
    $source->update(['code' => 'KAOS-LAMA']);
    $variant = variantWith(['M', 'Putih']);
    $options = [['name' => 'Size', 'values' => ['S', 'M', 'L']], ['name' => 'Warna', 'values' => ['Hitam', 'Putih']]];
    $all = array_map(fn (array $values): array => ['values' => $values], ProductVariantMatrix::combinations($options));

    postJson("/api/products/{$variant->ulid}/variants", ['options' => $options, 'variants' => $all])
        ->assertCreated()
        ->assertJsonPath('meta.created_count', 2)
        ->assertJsonPath('data.variant_group.options.0.name', 'Size')
        ->assertJsonPath('data.variant_combination.0', ['option' => 'Size', 'value' => 'M']);

    // Nama dan kode memakai dasar grup, bukan nama varian tempat permintaan dibuat.
    expect(variantWith(['L', 'Hitam'])->only(['code', 'name']))->toBe(['code' => 'KAOS-L-HIT', 'name' => 'Kaos Polos - L / Hitam'])
        ->and(ProductVariantGroup::query()->sole()->products()->count())->toBe(6);
});

it('menampilkan pratinjau tanpa menyimpan dan memakai kode yang masih bebas', function () {
    $source = variantSource();
    Product::factory()->create(['code' => 'kaos-m-put', 'company_id' => $this->company->id]);
    $url = "/api/products/{$source->ulid}/variants/preview";

    $rows = postJson($url, ['base_name' => 'Kaos Basic', ...variantPayload()])->assertOk()->json('data');

    expect($rows)->toHaveCount(4)
        ->and($rows[0])->toBe(['values' => ['S', 'Hitam'], 'code' => 'KAOS', 'name' => 'Kaos Polos', 'product_ulid' => $source->ulid])
        ->and($rows[3])->toBe(['values' => ['M', 'Putih'], 'code' => 'KAOS-M-PUT-2', 'name' => 'Kaos Basic - M / Putih', 'product_ulid' => null])
        ->and(ProductVariantGroup::query()->count())->toBe(0)
        ->and(Product::query()->count())->toBe(2);
});

it('menolak kode yang sudah dipakai di perusahaan yang sama saja', function () {
    $source = variantSource();
    Product::factory()->create(['code' => 'BRG-01', 'company_id' => $this->company->id]);
    Product::factory()->create(['code' => 'BRG-02', 'company_id' => Company::factory()->create()->id, 'branch_id' => null]);

    generateVariants($source, ['variants' => [
        ['values' => ['S', 'Putih'], 'code' => 'BRG-02'], ['values' => ['M', 'Hitam'], 'code' => 'brg-01'], ['values' => ['M', 'Putih'], 'code' => 'BRG-02'],
    ]])->assertStatus(422)->assertJsonValidationErrors(['variants.1.code', 'variants.2.code'])->assertJsonMissingValidationErrors('variants.0.code');
    expect(ProductVariantGroup::query()->count())->toBe(0);

    generateVariants($source, ['variants' => [['values' => ['S', 'Putih'], 'code' => 'BRG-02']]])->assertCreated();
    expect(variantWith(['S', 'Putih'])->code)->toBe('BRG-02');
});

it('membatalkan semuanya bila kode baru saja dipakai produk lain setelah diperiksa', function () {
    $source = variantSource();
    // Meniru permintaan lain yang menyimpan kode yang sama tepat sebelum varian ini disimpan.
    Product::creating(function (Product $variant): void {
        DB::table('products')->insert([
            ...$variant->only(['code', 'name', 'type', 'company_id', 'product_category_id', 'unit_id']),
            'ulid' => strtolower((string) Str::ulid()),
        ]);
    });

    generateVariants($source)->assertStatus(409)->assertJsonPath('error_code', 'product.variant_conflict');
    expect(Product::query()->count())->toBe(1)
        ->and($source->fresh()->variant_group_id)->toBeNull()
        ->and(ProductVariantGroup::query()->count())->toBe(0);
});

it('menjaga singkatan kode tetap berbeda serta nama dan kode tetap muat di kolomnya', function () {
    $options = [['name' => 'Isi', 'values' => ['Merah', 'Merah Muda', '1000 ml', '100 ml', '黑', 'XXXL']]];
    $codes = array_map(fn (array $values): string => ProductVariantMatrix::code('A', $options, $values), ProductVariantMatrix::combinations($options));
    expect($codes)->toBe(['A-MER', 'A-MER2', 'A-1000ML', 'A-100ML', 'A-V5', 'A-XXXL']);

    $source = variantSource(['code' => str_repeat('K', 255), 'name' => str_repeat('é', 255)]);
    generateVariants($source)->assertCreated();
    $variant = variantWith(['M', 'Putih']);

    expect(mb_strlen($variant->code))->toBe(255)->and($variant->code)->toEndWith('K-M-PUT')
        ->and(mb_strlen($variant->name))->toBe(255)->and($variant->name)->toEndWith('é - M / Putih');
});

it('menolak opsi yang melewati batas atau tidak lengkap', function (array $overrides, string $field) {
    generateVariants(variantSource(), $overrides)->assertStatus(422)->assertJsonValidationErrors($field);
    expect(ProductVariantGroup::query()->count())->toBe(0);
})->with([
    'tanpa opsi' => [['options' => []], 'options'],
    'empat opsi' => [['options' => array_map(fn (int $n): array => ['name' => "Opsi {$n}", 'values' => ['A']], range(1, 4))], 'options'],
    '21 nilai' => [['options' => [['name' => 'Nomor', 'values' => array_map(strval(...), range(1, 21))]]], 'options.0.values'],
    '101 lebih kombinasi' => [['options' => [
        ['name' => 'Nomor', 'values' => array_map(strval(...), range(1, 17))], ['name' => 'Warna', 'values' => ['A', 'B', 'C', 'D', 'E', 'F']],
    ]], 'options'],
    'nama opsi ganda' => [['options' => [['name' => 'Ukuran', 'values' => ['S']], ['name' => 'ukuran', 'values' => ['Hitam']]]], 'options'],
    'nilai ganda' => [['options' => [['name' => 'Ukuran', 'values' => ['S', 's']], ['name' => 'Warna', 'values' => ['Hitam']]]], 'options.0.values'],
    'produk asal tanpa kombinasi' => [['source_values' => null], 'source_values'],
    'nilai produk asal tidak terdaftar' => [['source_values' => ['XL', 'Hitam']], 'source_values'],
    'kombinasi tidak lengkap' => [['variants' => [['values' => ['S']]]], 'variants.0.values'],
]);

it('menerima tepat 100 kombinasi', function () {
    $options = [['name' => 'Nomor', 'values' => array_map(strval(...), range(1, 20))], ['name' => 'Warna', 'values' => ['A', 'B', 'C', 'D', 'E']]];
    $variants = array_map(fn (array $values): array => ['values' => $values], ProductVariantMatrix::combinations($options));

    generateVariants(variantSource(), ['options' => $options, 'source_values' => ['1', 'A'], 'variants' => $variants])
        ->assertCreated()->assertJsonPath('meta.created_count', 99);
});

it('menolak perubahan opsi yang merusak varian yang sudah ada', function () {
    $source = variantSource();
    generateVariants($source, ['variants' => [['values' => ['M', 'Putih']]]])->assertCreated();
    $size = ['name' => 'Ukuran', 'values' => ['S', 'M']];
    $color = ['name' => 'Warna', 'values' => ['Hitam', 'Putih']];

    foreach ([
        'product.variant_value_in_use' => ['options' => [['name' => 'Ukuran', 'values' => ['S', 'L']], $color], 'variants' => []],
        'product.variant_options_changed' => ['options' => [$color, $size], 'source_values' => ['Hitam', 'S'], 'variants' => []],
        'product.variant_source_mismatch' => ['source_values' => ['M', 'Hitam'], 'variants' => []],
    ] as $errorCode => $overrides) {
        generateVariants($source, $overrides)->assertStatus(422)->assertJsonPath('error_code', $errorCode);
        postJson("/api/products/{$source->ulid}/variants/preview", variantPayload($overrides))->assertStatus(422)->assertJsonPath('error_code', $errorCode);
    }

    postJson("/api/products/{$source->ulid}/variants", ['options' => [$size], 'variants' => []])
        ->assertStatus(422)->assertJsonPath('error_code', 'product.variant_options_changed');

    // Nilai yang belum dipakai produk mana pun boleh dihapus.
    generateVariants($source, ['options' => [['name' => 'Ukuran', 'values' => ['S', 'M', 'L']], $color], 'variants' => []])->assertOk();
    generateVariants($source, ['variants' => []])->assertOk()->assertJsonPath('data.variant_group.options.0.values', ['S', 'M']);
});

it('membatasi varian ke perusahaan aktif dan menjaga produk bersama tetap bersama', function () {
    $companyB = Company::factory()->create();
    $foreign = variantSource(['company_id' => $companyB->id]);
    generateVariants($foreign)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/products/{$foreign->ulid}/variants/preview", variantPayload())->assertForbidden();

    $shared = variantSource(['code' => 'BERSAMA']);
    DB::table('products')->where('id', $shared->id)->update(['company_id' => null]);
    // Kode produk bersama dibandingkan dengan produk semua perusahaan.
    Product::factory()->create(['code' => 'BERSAMA-M-PUT', 'company_id' => $companyB->id, 'branch_id' => null]);
    generateVariants($shared)->assertCreated();

    expect(variantWith(['M', 'Putih'])->only(['company_id', 'code']))->toBe(['company_id' => null, 'code' => 'BERSAMA-M-PUT-2'])
        ->and(variantWith(['M', 'Putih'])->ulid)->toHaveLength(26)
        ->and(ProductVariantGroup::query()->sole()->company_id)->toBeNull();

    Sanctum::actingAs(createCompanyUser($companyB, ['product', 'product.create', 'product.edit']));
    generateVariants($shared)->assertForbidden();
});

it('butuh izin menambah dan mengubah produk sekaligus', function (array $permissions) {
    $source = variantSource();
    Sanctum::actingAs(createCompanyUser($this->company, $permissions));

    generateVariants($source)->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
    postJson("/api/products/{$source->ulid}/variants/preview", variantPayload())->assertForbidden();
    expect(ProductVariantGroup::query()->count())->toBe(0);
})->with([[['product', 'product.create']], [['product', 'product.edit']], [['product.create', 'product.edit']]]);

it('menampilkan grup di daftar tanpa kueri per baris dan varian lain hanya di detail', function () {
    generateVariants(variantSource())->assertCreated();
    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        getJson('/api/products')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $before = $countQueries();
    generateVariants(variantSource(['code' => 'JAKET', 'name' => 'Jaket']))->assertCreated();

    expect($countQueries())->toBe($before);

    $plain = variantSource(['code' => 'TOPI', 'name' => 'Topi']);
    $row = getJson('/api/products?search=KAOS-M-PUT')->assertOk()->json('data.0');
    expect($row['variant_group']['ulid'])->toBe(variantGroupOf('KAOS-M-PUT')->ulid)
        ->and($row['variant_combination'][1])->toBe(['option' => 'Warna', 'value' => 'Putih'])
        ->and($row)->not->toHaveKey('variants');

    $sibling = Product::query()->where('code', 'KAOS')->sole();
    getJson("/api/products/{$row['ulid']}")->assertOk()->assertJsonCount(3, 'data.variants')->assertJsonPath('data.variants.0', [
        'ulid' => $sibling->ulid, 'code' => 'KAOS', 'name' => 'Kaos Polos',
        'combination' => [['option' => 'Ukuran', 'value' => 'S'], ['option' => 'Warna', 'value' => 'Hitam']], 'status' => 'active',
    ]);
    getJson("/api/products/{$plain->ulid}")->assertOk()->assertJsonPath('data.variant_group', null)->assertJsonPath('data.variants', []);
    putJson("/api/products/{$row['ulid']}", ['selling_price' => 75000])->assertOk()->assertJsonPath('data.variant_combination.0.value', 'M');
});

function variantGroupOf(string $code): ProductVariantGroup
{
    return Product::query()->where('code', $code)->sole()->variantGroup()->sole();
}

it('menghapus satu anggota saja lalu menghapus grup bersama anggota terakhir', function () {
    $source = variantSource();
    generateVariants($source, ['variants' => [['values' => ['M', 'Putih']]]])->assertCreated();
    $variant = variantWith(['M', 'Putih']);

    deleteJson("/api/products/{$source->ulid}")->assertNoContent();
    expect(ProductVariantGroup::query()->sole()->products()->pluck('id')->all())->toBe([$variant->id]);

    deleteJson("/api/products/{$variant->ulid}")->assertNoContent();
    expect(ProductVariantGroup::query()->count())->toBe(0);
});

it('menerima barang ke stok varian sendiri tanpa menyentuh varian lain', function () {
    FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['status' => 'active']);
    foreach ([['11300', 'asset', 'debit'], ['21150', 'liability', 'credit']] as [$code, $type, $normal]) {
        Account::factory()->create(['coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true]);
    }
    $box = Unit::factory()->create();
    $source = variantSource();
    $source->unitConversions()->create(['unit_id' => $box->id, 'factor' => '12']);
    generateVariants($source)->assertCreated();
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    foreach ([['M', 'Putih', 3], ['M', 'Hitam', 1]] as [$size, $color, $quantity]) {
        $lines[] = ['product_id' => variantWith([$size, $color])->id, 'unit_id' => $box->id, 'quantity' => $quantity, 'unit_price' => 120000];
    }
    putJson("/api/purchase-orders/{$order->ulid}", ['items' => $lines])->assertOk();
    $order->update(['status' => 'confirmed']);

    postJson('/api/goods-receipts', [
        'purchase_order_id' => $order->id, 'warehouse_id' => $order->warehouse_id, 'receipt_date' => '2026-03-06', 'status' => 'confirmed',
        'items' => $order->items()->get()->map(fn ($line): array => [
            'purchase_order_item_id' => $line->id, 'product_id' => $line->product_id, 'unit_id' => $box->id, 'unit_price' => 120000,
            'quantity_received' => $line->quantity, 'quantity_accepted' => $line->quantity, 'quantity_rejected' => 0,
        ])->all(),
    ])->assertCreated();

    $balances = StockMovement::query()->pluck('balance_after', 'product_id')->map(fn ($balance): string => bcadd((string) $balance, '0', 2))->all();
    expect($balances)->toEqualCanonicalizing([
        variantWith(['M', 'Putih'])->id => '36.00',
        variantWith(['M', 'Hitam'])->id => '12.00',
    ])->and($balances)->not->toHaveKey($source->id);
});
