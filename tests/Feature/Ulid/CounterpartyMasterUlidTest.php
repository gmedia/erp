<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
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
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
 */
function counterpartyUlidCases(): array
{
    return [
        'customers' => [Customer::class, 'customers', 'customers', 'customer'],
        'customer-categories' => [CustomerCategory::class, 'customer_categories', 'customer-categories', 'customer_category'],
        'suppliers' => [Supplier::class, 'suppliers', 'suppliers', 'supplier'],
        'supplier-categories' => [SupplierCategory::class, 'supplier_categories', 'supplier-categories', 'supplier_category'],
    ];
}

function counterpartyUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

foreach (counterpartyUlidCases() as $label => [$model, $table, $path, $permission]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission) {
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

        test('show update destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission) {
            counterpartyUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            putJson("/api/{$path}/{$record->ulid}", ['name' => 'Nama Diperbarui'] + ($model === Customer::class || $model === Supplier::class ? ['email' => $record->email, 'status' => 'active'] : []))
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid)
                ->assertJsonPath('data.name', 'Nama Diperbarui');

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();

            expect($model::query()->whereKey($record->id)->exists())->toBeFalse();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            counterpartyUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            counterpartyUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid pada setiap baris', function () use ($model, $path, $permission) {
            counterpartyUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);
        });
    });
}

foreach (['customers' => [Customer::class, 'customer'], 'suppliers' => [Supplier::class, 'supplier']] as $path => [$model, $permission]) {
    test("ulid {$path} milik perusahaan lain tetap ditolak 403 untuk show update destroy", function () use ($model, $path, $permission) {
        counterpartyUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        getJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/{$path}/{$foreign->ulid}", ['name' => 'Diubah'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($model::query()->whereKey($foreign->id)->value('name'))->toBe($foreign->name);
    });
}

foreach (['customers' => [Customer::class, 'customer'], 'customer-categories' => [CustomerCategory::class, 'customer_category'], 'suppliers' => [Supplier::class, 'supplier'], 'supplier-categories' => [SupplierCategory::class, 'supplier_category']] as $path => [$model, $permission]) {
    test("lookup koleksi {$path}?id= tanpa path numerik (fallback nonaktif)", function () use ($model, $path, $permission) {
        config(['ulid.numeric_route_fallback' => false]);
        counterpartyUlidActor($permission);
        $record = $model::factory()->create();
        $other = $model::factory()->create();

        getJson("/api/{$path}/{$record->id}")->assertNotFound();

        $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$record->id])
            ->and(collect($response->json('data'))->pluck('id')->contains($other->id))->toBeFalse();
    });
}

foreach (['customers' => [Customer::class, 'customer'], 'suppliers' => [Supplier::class, 'supplier']] as $path => [$model, $permission]) {
    test("lookup koleksi {$path}?id= tidak membocorkan id milik perusahaan lain", function () use ($model, $path, $permission) {
        config(['ulid.numeric_route_fallback' => false]);
        counterpartyUlidActor($permission);
        $foreign = $model::factory()->create(['company_id' => Company::factory()->create()->id]);

        $response = getJson("/api/{$path}?id={$foreign->id}&per_page=50")->assertOk();

        expect($response->json('data'))->toBe([]);
    });

}

foreach (['customers', 'customer-categories', 'suppliers', 'supplier-categories'] as $path) {
    test("user tanpa permission ditolak 403 pada /api/{$path} (index dan show ulid)", function () use ($path) {
        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        $model = collect(counterpartyUlidCases())->first(fn (array $case) => $case[2] === $path)[0];
        $record = $model::factory()->create();

        getJson("/api/{$path}")->assertForbidden();
        getJson("/api/{$path}?id={$record->id}&per_page=50")->assertForbidden();
        getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
    });
}

test('lookup accounts?id= (opsional-paginasi) mengembalikan akun ke-60+ secara tepat', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['account']), ['*']);
    $version = CoaVersion::query()->where('status', 'active')->first()
        ?? CoaVersion::factory()->create(['status' => 'active']);
    $accounts = Account::factory()->count(60)->create(['coa_version_id' => $version->id]);
    $target = $accounts->last();

    $response = getJson("/api/accounts?id={$target->id}&per_page=50")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$target->id]);
});

test('lookup products?id= (search-or-primary) tepat dan tidak membocorkan produk perusahaan lain', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['product']), ['*']);
    $own = Product::factory()->create();
    $other = Product::factory()->create();
    $foreign = Product::factory()->create(['company_id' => Company::factory()->create()->id]);

    $response = getJson("/api/products?id={$own->id}&per_page=50")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$own->id])
        ->and(collect($response->json('data'))->pluck('id')->contains($other->id))->toBeFalse();

    expect(getJson("/api/products?id={$foreign->id}&per_page=50")->assertOk()->json('data'))->toBe([]);
});

test('lookup users?id= mengembalikan user tepat dan pencarian orWhere tidak melebarkan filter id', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['user']), ['*']);
    $target = User::factory()->create(['name' => 'Budi Santoso', 'email' => 'budi.santoso@perusahaan.contoh']);
    $other = User::factory()->create(['name' => 'Budi Hartono', 'email' => 'budi.hartono@perusahaan.contoh']);

    $byId = getJson("/api/users?id={$target->id}")->assertOk();

    expect(collect($byId->json('data'))->pluck('id')->all())->toBe([$target->id]);

    $combined = getJson("/api/users?id={$target->id}&search=Budi")->assertOk();

    expect(collect($combined->json('data'))->pluck('id')->all())->toBe([$target->id])
        ->and(collect($combined->json('data'))->pluck('id')->contains($other->id))->toBeFalse();
});

test('NotificationTargetUrlUlidMigrator mengonversi url customers dan suppliers ke ulid', function () {
    $customer = Customer::factory()->create();
    $supplier = Supplier::factory()->create();

    foreach ([["/customers/{$customer->id}", $customer], ["/suppliers/{$supplier->id}", $supplier]] as [$url, $record]) {
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\GenericAppNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => json_encode(['target_url' => $url], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-counterparty-' . $notificationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(2);

    $urls = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    expect($urls)->toContain("/customers/{$customer->ulid}")
        ->and($urls)->toContain("/suppliers/{$supplier->ulid}");
});
