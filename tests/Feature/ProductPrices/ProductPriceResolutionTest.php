<?php

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Branch;
use App\Models\CustomerCategory;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('product-prices');

/**
 * Helper lokal: buat produk dengan selling_price katalog yang diketahui.
 */
function makeProductWithCatalogPrice(string $price = '1000.00'): Product
{
    return Product::factory()->create(['selling_price' => $price]);
}

/**
 * Helper lokal: panggil resolver dengan tanggal transaksi tetap agar deterministik.
 */
function resolvePrice(Product $product, ?int $categoryId, ?int $branchId, string $date, string $qty): array
{
    return app(ResolveProductPriceAction::class)->execute(
        product: $product,
        customerCategoryId: $categoryId,
        branchId: $branchId,
        transactionDate: Carbon::parse($date),
        quantity: $qty,
    );
}

describe('ProductPrice CRUD & otorisasi', function () {
    test('index menyaring berdasarkan search produk dan is_active', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['product_price']), ['*']);

        $match = Product::factory()->create(['name' => 'Kabel Filter Uji', 'selling_price' => '1000.00']);
        $other = Product::factory()->create(['name' => 'Lampu Lain Uji', 'selling_price' => '1000.00']);
        ProductPrice::factory()->create(['product_id' => $match->id, 'is_active' => true]);
        ProductPrice::factory()->create(['product_id' => $match->id, 'is_active' => false]);
        ProductPrice::factory()->create(['product_id' => $other->id, 'is_active' => true]);

        getJson('/api/product-prices?search=Kabel%20Filter%20Uji')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        getJson('/api/product-prices?search=Kabel%20Filter%20Uji&is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', true);

        getJson('/api/product-prices?search=Kabel%20Filter%20Uji&is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', false);
    });

    test('store, show, update, dan destroy berjalan dengan izin lengkap', function () {
        Sanctum::actingAs(createTestUserWithPermissions([
            'product_price', 'product_price.create', 'product_price.edit', 'product_price.delete',
        ]), ['*']);

        $product = makeProductWithCatalogPrice();

        $created = postJson('/api/product-prices', [
            'product_id' => $product->id,
            'price' => '900.00',
            'min_qty' => '10.00',
            'effective_from' => '2026-01-01',
        ]);
        $created->assertCreated()->assertJsonPath('data.price', '900.00');
        $id = $created->json('data.id');

        getJson("/api/product-prices/{$id}")
            ->assertOk()
            ->assertJsonPath('data.min_qty', '10.00');

        putJson("/api/product-prices/{$id}", ['price' => '850.00', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.price', '850.00')
            ->assertJsonPath('data.is_active', false);

        deleteJson("/api/product-prices/{$id}")->assertNoContent();
        expect(ProductPrice::query()->find($id))->toBeNull();
    });

    test('index memfilter berdasarkan product_id', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['product_price']), ['*']);

        $a = makeProductWithCatalogPrice();
        $b = makeProductWithCatalogPrice();
        ProductPrice::factory()->create(['product_id' => $a->id, 'customer_category_id' => null, 'effective_from' => '2026-01-01']);
        ProductPrice::factory()->create(['product_id' => $b->id, 'customer_category_id' => null, 'effective_from' => '2026-01-01']);

        $response = getJson("/api/product-prices?product_id={$a->id}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.product.id'))->toBe($a->id);
    });

    test('tanpa izin product_price ditolak 403', function () {
        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);

        getJson('/api/product-prices')->assertForbidden();
    });

    test('store tanpa izin create ditolak 403 walau punya izin baca', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['product_price']), ['*']);

        $product = makeProductWithCatalogPrice();

        postJson('/api/product-prices', [
            'product_id' => $product->id,
            'price' => '900.00',
            'effective_from' => '2026-01-01',
        ])->assertForbidden();
    });

    test('update dan delete tanpa izin masing-masing ditolak 403', function () {
        $product = makeProductWithCatalogPrice();
        $price = ProductPrice::factory()->create([
            'product_id' => $product->id,
            'customer_category_id' => null,
            'effective_from' => '2026-01-01',
        ]);

        Sanctum::actingAs(createTestUserWithPermissions(['product_price']), ['*']);

        putJson("/api/product-prices/{$price->id}", ['price' => '1.00'])->assertForbidden();
        deleteJson("/api/product-prices/{$price->id}")->assertForbidden();
    });

    test('resolve tidak tertangkap oleh rute {product_price}', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['product_price']), ['*']);

        $product = makeProductWithCatalogPrice();

        getJson("/api/product-prices/resolve?product_id={$product->id}&quantity=1&transaction_date=2026-06-01")
            ->assertOk()
            ->assertJsonPath('data.price_source', 'catalog_default');
    });
});

describe('Resolver harga ProductPrice V2', function () {
    test('volume tier min_qty: kuantitas memilih tier terbesar yang terpenuhi', function () {
        $product = makeProductWithCatalogPrice('1000.00');
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '1000.00', 'min_qty' => '1.00', 'effective_from' => '2026-01-01']);
        $tier10 = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'min_qty' => '10.00', 'effective_from' => '2026-01-01']);
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '800.00', 'min_qty' => '100.00', 'effective_from' => '2026-01-01']);

        $result = resolvePrice($product, null, null, '2026-06-01', '15');

        expect($result['product_price_id'])->toBe($tier10->id)
            ->and($result['unit_price'])->toBe('900.00')
            ->and($result['price_source'])->toBe('price_list');
    });

    test('override cabang mengungguli harga global', function () {
        $product = makeProductWithCatalogPrice();
        $branch = Branch::factory()->create();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '1000.00', 'effective_from' => '2026-01-01']);
        $override = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => $branch->id, 'price' => '750.00', 'effective_from' => '2026-01-01']);

        $result = resolvePrice($product, null, $branch->id, '2026-06-01', '1');

        expect($result['product_price_id'])->toBe($override->id)
            ->and($result['unit_price'])->toBe('750.00');
    });

    test('kategori pelanggan cocok mengungguli wildcard kategori', function () {
        $product = makeProductWithCatalogPrice();
        $category = CustomerCategory::factory()->create();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '1000.00', 'effective_from' => '2026-01-01']);
        $categoryPrice = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => $category->id, 'price' => '700.00', 'effective_from' => '2026-01-01']);

        $result = resolvePrice($product, $category->id, null, '2026-06-01', '1');

        expect($result['product_price_id'])->toBe($categoryPrice->id)
            ->and($result['unit_price'])->toBe('700.00');
    });

    test('tie-breaker priority tertinggi menang bila spesifisitas dan min_qty sama', function () {
        $product = makeProductWithCatalogPrice();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '950.00', 'priority' => 1, 'effective_from' => '2026-01-01']);
        $winner = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'priority' => 5, 'effective_from' => '2026-01-01']);

        $result = resolvePrice($product, null, null, '2026-06-01', '1');

        expect($result['product_price_id'])->toBe($winner->id);
    });

    test('rentang effective_from dan effective_until dihormati', function () {
        $product = makeProductWithCatalogPrice();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'effective_from' => '2026-03-01', 'effective_until' => '2026-03-31']);

        // Sebelum mulai berlaku: fallback ke katalog.
        expect(resolvePrice($product, null, null, '2026-02-15', '1')['price_source'])->toBe('catalog_default');
        // Dalam rentang: harga daftar.
        expect(resolvePrice($product, null, null, '2026-03-15', '1')['price_source'])->toBe('price_list');
        // Setelah berakhir: fallback ke katalog.
        expect(resolvePrice($product, null, null, '2026-04-02', '1')['price_source'])->toBe('catalog_default');
    });

    test('effective_until null berarti berlaku tanpa batas akhir', function () {
        $product = makeProductWithCatalogPrice();
        $open = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'effective_from' => '2026-01-01', 'effective_until' => null]);

        expect(resolvePrice($product, null, null, '2030-01-01', '1')['product_price_id'])->toBe($open->id);
    });

    test('is_active=false dikecualikan dari resolusi', function () {
        $product = makeProductWithCatalogPrice('1000.00');
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '500.00', 'is_active' => false, 'effective_from' => '2026-01-01']);

        $result = resolvePrice($product, null, null, '2026-06-01', '1');

        expect($result['price_source'])->toBe('catalog_default')
            ->and($result['unit_price'])->toBe('1000.00');
    });

    test('fallback catalog_default memakai selling_price tanpa pajak inklusif', function () {
        $product = makeProductWithCatalogPrice('1234.50');

        $result = resolvePrice($product, null, null, '2026-06-01', '1');

        expect($result)->toMatchArray([
            'unit_price' => '1234.50',
            'price_source' => 'catalog_default',
            'is_tax_inclusive' => false,
            'product_price_id' => null,
        ]);
    });

    test('price_list membawa is_tax_inclusive dan min_qty dari baris yang cocok', function () {
        $product = makeProductWithCatalogPrice();
        $row = ProductPrice::factory()->create([
            'product_id' => $product->id,
            'customer_category_id' => null,
            'price' => '880.00',
            'min_qty' => '5.00',
            'is_tax_inclusive' => true,
            'effective_from' => '2026-01-01',
        ]);

        $result = resolvePrice($product, null, null, '2026-06-01', '5');

        expect($result)->toMatchArray([
            'unit_price' => '880.00',
            'price_source' => 'price_list',
            'is_tax_inclusive' => true,
            'product_price_id' => $row->id,
            'currency' => 'IDR',
            'min_qty' => '5.00',
        ]);
    });
});

describe('Batas tanggal, tie-breaker, dan validasi', function () {
    test('batas inklusif: effective_from dan effective_until sama-sama berlaku', function () {
        $product = makeProductWithCatalogPrice();
        $row = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'effective_from' => '2026-03-01', 'effective_until' => '2026-03-31']);

        expect(resolvePrice($product, null, null, '2026-03-01', '1')['product_price_id'])->toBe($row->id);
        expect(resolvePrice($product, null, null, '2026-03-31', '1')['product_price_id'])->toBe($row->id);
        expect(resolvePrice($product, null, null, '2026-02-28', '1')['price_source'])->toBe('catalog_default');
        expect(resolvePrice($product, null, null, '2026-04-01', '1')['price_source'])->toBe('catalog_default');
    });

    test('tie-breaker: effective_from terbaru menang bila spesifisitas, min_qty, dan priority sama', function () {
        $product = makeProductWithCatalogPrice();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '950.00', 'effective_from' => '2026-01-01']);
        $newer = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'effective_from' => '2026-02-01']);

        expect(resolvePrice($product, null, null, '2026-06-01', '1')['product_price_id'])->toBe($newer->id);
    });

    test('tie-breaker: id terbaru menang bila semua kriteria lain sama', function () {
        $product = makeProductWithCatalogPrice();
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '950.00', 'effective_from' => '2026-01-01']);
        $latestId = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'price' => '900.00', 'effective_from' => '2026-01-01']);

        expect(resolvePrice($product, null, null, '2026-06-01', '1')['product_price_id'])->toBe($latestId->id);
    });

    test('spesifisitas cabang mengalahkan kategori: branch match > category match', function () {
        $product = makeProductWithCatalogPrice();
        $branch = Branch::factory()->create();
        $category = CustomerCategory::factory()->create();

        // Kategori cocok, cabang wildcard, priority sangat tinggi: tetap kalah dari cabang cocok.
        ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => $category->id, 'branch_id' => null, 'price' => '700.00', 'priority' => 99, 'effective_from' => '2026-01-01']);
        $branchRow = ProductPrice::factory()->create(['product_id' => $product->id, 'customer_category_id' => null, 'branch_id' => $branch->id, 'price' => '800.00', 'priority' => 0, 'effective_from' => '2026-01-01']);

        expect(resolvePrice($product, $category->id, $branch->id, '2026-06-01', '1')['product_price_id'])->toBe($branchRow->id);
    });
});

describe('Validasi ProductPrice (422) dan respons 201', function () {
    beforeEach(function () {
        Sanctum::actingAs(createTestUserWithPermissions([
            'product_price', 'product_price.create', 'product_price.edit', 'product_price.delete',
        ]), ['*']);
    });

    test('store: currency non-IDR ditolak 422', function () {
        $product = makeProductWithCatalogPrice();

        postJson('/api/product-prices', [
            'product_id' => $product->id, 'price' => '900.00', 'effective_from' => '2026-01-01', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
    });

    test('update: currency non-IDR ditolak 422', function () {
        $price = ProductPrice::factory()->create(['product_id' => makeProductWithCatalogPrice()->id, 'customer_category_id' => null, 'effective_from' => '2026-01-01']);

        putJson("/api/product-prices/{$price->id}", ['currency' => 'USD'])
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
    });

    test('store: min_qty, price, dan null eksplisit pada kolom NOT NULL ditolak 422', function () {
        $product = makeProductWithCatalogPrice();
        $base = ['product_id' => $product->id, 'price' => '900.00', 'effective_from' => '2026-01-01'];

        postJson('/api/product-prices', [...$base, 'min_qty' => 0])->assertUnprocessable()->assertJsonValidationErrors('min_qty');
        postJson('/api/product-prices', [...$base, 'price' => -1])->assertUnprocessable()->assertJsonValidationErrors('price');

        foreach (['min_qty', 'currency', 'is_tax_inclusive', 'priority', 'is_active'] as $field) {
            postJson('/api/product-prices', [...$base, $field => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    });

    test('update: explicit null pada kolom NOT NULL ditolak 422', function () {
        $price = ProductPrice::factory()->create(['product_id' => makeProductWithCatalogPrice()->id, 'customer_category_id' => null, 'effective_from' => '2026-01-01']);

        foreach (['min_qty', 'currency', 'is_active', 'priority'] as $field) {
            putJson("/api/product-prices/{$price->id}", [$field => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    });

    test('partial PUT yang membuat effective_until < effective_from ditolak 422 (kedua arah)', function () {
        $price = ProductPrice::factory()->create([
            'product_id' => makeProductWithCatalogPrice()->id,
            'customer_category_id' => null,
            'effective_from' => '2026-03-01',
            'effective_until' => '2026-03-31',
        ]);

        // Hanya effective_until dikirim, lebih awal dari effective_from tersimpan.
        putJson("/api/product-prices/{$price->id}", ['effective_until' => '2026-02-15'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_until');

        // Hanya effective_from dikirim, melewati effective_until tersimpan.
        putJson("/api/product-prices/{$price->id}", ['effective_from' => '2026-04-10'])
            ->assertUnprocessable()->assertJsonValidationErrors('effective_until');
    });

    test('store: price 0 dan min_qty 0.01 diterima (batas valid)', function () {
        $product = makeProductWithCatalogPrice();

        postJson('/api/product-prices', [
            'product_id' => $product->id, 'price' => '0', 'min_qty' => '0.01', 'effective_from' => '2026-01-01',
        ])->assertCreated();
    });

    test('store tanpa field opsional menghasilkan 201 terhidrasi default (is_active, currency, company_id, min_qty)', function () {
        $product = makeProductWithCatalogPrice();

        postJson('/api/product-prices', [
            'product_id' => $product->id, 'price' => '900.00', 'effective_from' => '2026-01-01',
        ])
            ->assertCreated()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.company_id', 1)
            ->assertJsonPath('data.min_qty', '1.00');
    });

    test('resolve: quantity 0 ditolak 422 (min:0.01)', function () {
        $product = makeProductWithCatalogPrice();

        getJson("/api/product-prices/resolve?product_id={$product->id}&quantity=0")
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
    });
});
