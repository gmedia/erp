<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('product-prices', 'branch-isolation');

/**
 * Pengguna dengan izin harga produk. $branch null = tanpa cabang (unscoped).
 * $viewAll true = memiliki `view_all_branches` (tetap unscoped walau punya cabang).
 */
function priceScopeUser(?Branch $branch, bool $viewAll = false): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $names = ['product_price', 'product_price.create', 'product_price.edit', 'product_price.delete'];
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
 * Baris harga untuk produk tertentu (kategori wildcard) dengan cabang opsional.
 */
function priceRowFor(Product $product, ?Branch $branch): ProductPrice
{
    return ProductPrice::factory()->create([
        'product_id' => $product->id,
        'customer_category_id' => null,
        'branch_id' => $branch?->id,
        'price' => '900.00',
        'effective_from' => '2026-01-01',
        'effective_until' => null,
    ]);
}

it('scoped user hanya melihat baris cabang sendiri dan baris global, tidak cabang lain', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $ownRow = priceRowFor($product, $own);
    $globalRow = priceRowFor($product, null);
    $otherRow = priceRowFor($product, $other);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    $ids = collect(getJson('/api/product-prices')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toContain($ownRow->id, $globalRow->id)
        ->and($ids)->not->toContain($otherRow->id);
});

it('scoped user tidak bisa membaca detail baris cabang lain (404) namun bisa baca baris global', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $otherRow = priceRowFor($product, $other);
    $globalRow = priceRowFor($product, null);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    getJson("/api/product-prices/{$otherRow->id}")->assertNotFound();
    getJson("/api/product-prices/{$globalRow->id}")->assertOk();
});

it('scoped user tidak bisa mengubah atau menghapus baris cabang lain maupun aturan global (403)', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $otherRow = priceRowFor($product, $other);
    $globalRow = priceRowFor($product, null);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    putJson("/api/product-prices/{$otherRow->id}", ['price' => '1.00'])->assertNotFound();
    putJson("/api/product-prices/{$globalRow->id}", ['price' => '1.00'])->assertForbidden();
    deleteJson("/api/product-prices/{$globalRow->id}")->assertForbidden();

    expect($globalRow->fresh()->price)->toBe('900.00')
        ->and(ProductPrice::query()->whereKey($otherRow->id)->exists())->toBeTrue();
});

it('scoped user tidak bisa membuat aturan global atau untuk cabang lain (403)', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    $payload = ['product_id' => $product->id, 'price' => '800.00', 'effective_from' => '2026-01-01'];

    postJson('/api/product-prices', $payload)->assertForbidden();
    postJson('/api/product-prices', [...$payload, 'branch_id' => $other->id])->assertForbidden();
    postJson('/api/product-prices', [...$payload, 'branch_id' => $own->id])->assertCreated();
});

it('scoped user boleh memindahkan baris cabang sendiri hanya ke cabang sendiri (cabang lain 403)', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $ownRow = priceRowFor($product, $own);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    putJson("/api/product-prices/{$ownRow->id}", ['branch_id' => $other->id])->assertForbidden();
    putJson("/api/product-prices/{$ownRow->id}", ['branch_id' => null])->assertForbidden();
    putJson("/api/product-prices/{$ownRow->id}", ['price' => '850.00'])
        ->assertOk()
        ->assertJsonPath('data.price', '850.00');
});

it('scoped user tidak bisa menghapus baris cabang lain (404)', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $otherRow = priceRowFor($product, $other);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    deleteJson("/api/product-prices/{$otherRow->id}")->assertNotFound();

    expect(ProductPrice::query()->whereKey($otherRow->id)->exists())->toBeTrue();
});

it('migrasi izin product_price: down() lalu up() tidak melempar exception', function () {
    $migration = require database_path('migrations/2026_12_10_000012_add_product_price_permissions.php');

    $migration->down();
    expect(Permission::query()->where('name', 'product_price')->exists())->toBeFalse();

    $migration->up();
    $parent = Permission::query()->where('name', 'product_price')->first();

    expect($parent)->not->toBeNull()
        ->and(Permission::query()->where('parent_id', $parent->id)->count())->toBe(3);
});

it('resolve: scoped user yang meminta cabang lain ditolak 403; tanpa branch_id memakai cabang sendiri', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $ownRow = priceRowFor($product, $own);
    priceRowFor($product, $other);

    Sanctum::actingAs(priceScopeUser($own), ['*']);

    getJson("/api/product-prices/resolve?product_id={$product->id}&branch_id={$other->id}&transaction_date=2026-06-01")
        ->assertForbidden();

    getJson("/api/product-prices/resolve?product_id={$product->id}&transaction_date=2026-06-01")
        ->assertOk()
        ->assertJsonPath('data.product_price_id', $ownRow->id);
});

it('user view_all_branches tidak dibatasi cabang: bisa membaca dan mengubah cabang mana pun', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $product = Product::factory()->create(['selling_price' => '1000.00']);

    $otherRow = priceRowFor($product, $other);
    $globalRow = priceRowFor($product, null);

    Sanctum::actingAs(priceScopeUser($own, viewAll: true), ['*']);

    $ids = collect(getJson('/api/product-prices')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toContain($otherRow->id, $globalRow->id);

    getJson("/api/product-prices/{$otherRow->id}")->assertOk();
    putJson("/api/product-prices/{$otherRow->id}", ['price' => '700.00'])->assertOk();
    putJson("/api/product-prices/{$globalRow->id}", ['price' => '700.00'])->assertOk();
});
