<?php

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductPrice;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string, 4: array<string, mixed>}>
 */
function productWarehouseUlidCases(): array
{
    return [
        'products' => [Product::class, 'products', 'products', 'product', ['name' => 'Produk Diperbarui']],
        'product-categories' => [ProductCategory::class, 'product_categories', 'product-categories', 'product_category', ['name' => 'Kategori Diperbarui']],
        'product-prices' => [ProductPrice::class, 'product_prices', 'product-prices', 'product_price', ['price' => '4321.00']],
        'units' => [Unit::class, 'units', 'units', 'unit', ['name' => 'Unit Diperbarui']],
        'warehouses' => [Warehouse::class, 'warehouses', 'warehouses', 'warehouse', ['name' => 'Gudang Diperbarui']],
    ];
}

function productWarehouseUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

foreach (productWarehouseUlidCases() as $label => [$model, $table, $path, $permission, $updatePayload]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission, $updatePayload) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create();

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show update destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission, $updatePayload) {
            productWarehouseUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            putJson("/api/{$path}/{$record->ulid}", $updatePayload)
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();

            expect($model::query()->whereKey($record->id)->exists())->toBeFalse();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            productWarehouseUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            productWarehouseUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid pada setiap baris', function () use ($model, $path, $permission) {
            productWarehouseUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);
        });

        test('lookup koleksi tanpa path numerik (fallback nonaktif)', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            productWarehouseUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();

            $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();

            expect(collect($response->json('data'))->pluck('id')->all())->toBe([$record->id])
                ->and(collect($response->json('data'))->pluck('id')->contains($other->id))->toBeFalse();
        });
    });
}

foreach (['products' => [Product::class, 'product'], 'warehouses' => [Warehouse::class, 'warehouse']] as $path => [$model, $permission]) {
    test("ulid {$path} milik perusahaan lain tetap ditolak 403 untuk show update destroy", function () use ($model, $path, $permission) {
        productWarehouseUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        getJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/{$path}/{$foreign->ulid}", ['name' => 'Diubah'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($model::query()->whereKey($foreign->id)->value('name'))->toBe($foreign->name);
    });

    test("lookup koleksi {$path}?id= tidak membocorkan id milik perusahaan lain", function () use ($model, $path, $permission) {
        config(['ulid.numeric_route_fallback' => false]);
        productWarehouseUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        $response = getJson("/api/{$path}?id={$foreign->id}&per_page=50")->assertOk();

        expect($response->json('data'))->toBe([]);
    });
}

foreach (['products', 'product-categories', 'product-prices', 'units', 'warehouses'] as $path) {
    test("user tanpa permission ditolak 403 pada /api/{$path} (index dan show ulid)", function () use ($path) {
        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        $model = collect(productWarehouseUlidCases())->first(fn (array $case) => $case[2] === $path)[0];
        $record = $model::factory()->create();

        getJson("/api/{$path}")->assertForbidden();
        getJson("/api/{$path}?id={$record->id}&per_page=50")->assertForbidden();
        getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
    });
}

test('NotificationTargetUrlUlidMigrator mengonversi url products dan warehouses ke ulid', function () {
    $product = Product::factory()->create();
    $warehouse = Warehouse::factory()->create();

    foreach ([["/products/{$product->id}", $product], ["/warehouses/{$warehouse->id}", $warehouse]] as [$url, $record]) {
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\GenericAppNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => json_encode(['target_url' => $url], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-product-warehouse-' . $notificationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(2);

    $urls = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    expect($urls)->toContain("/products/{$product->ulid}")
        ->and($urls)->toContain("/warehouses/{$warehouse->ulid}");
});
