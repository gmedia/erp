<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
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
