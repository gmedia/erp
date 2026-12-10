<?php

use App\Models\Company;
use App\Models\InventoryStocktake;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Warehouse;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
 */
function inventoryDocumentUlidCases(): array
{
    return [
        'inventory-stocktakes' => [InventoryStocktake::class, 'inventory_stocktakes', 'inventory-stocktakes', 'inventory_stocktake'],
        'stock-adjustments' => [StockAdjustment::class, 'stock_adjustments', 'stock-adjustments', 'stock_adjustment'],
        'stock-transfers' => [StockTransfer::class, 'stock_transfers', 'stock-transfers', 'stock_transfer'],
    ];
}

function inventoryDocumentUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

/**
 * Dokumen draft milik perusahaan aktif (gudang bawaan factory).
 */
function inventoryDocumentUlidDraft(string $model): Model
{
    return $model::factory()->create(['status' => 'draft', 'notes' => null]);
}

foreach (inventoryDocumentUlidCases() as $label => [$model, $table, $path, $permission]) {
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
            inventoryDocumentUlidActor($permission);
            $record = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            putJson("/api/{$path}/{$record->ulid}", ['notes' => 'Catatan diperbarui'])
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid)
                ->assertJsonPath('data.notes', 'Catatan diperbarui');

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();
        });

        test('endpoint items menerima ulid dokumen induk dan menolak id numerik saat fallback nonaktif', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            inventoryDocumentUlidActor($permission);
            $record = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}/{$record->ulid}/items")->assertOk();
            getJson("/api/{$path}/{$record->id}/items")->assertNotFound();
            postJson("/api/{$path}/{$record->id}/items", ['items' => []])->assertNotFound();
        });

        test('fallback numerik nonaktif menolak id numerik dan ulid acak 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            inventoryDocumentUlidActor($permission);
            $record = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            putJson("/api/{$path}/{$record->id}", ['notes' => 'X'])->assertNotFound();
            deleteJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson('/api/' . $path . '/' . strtolower((string) Str::ulid()))->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            inventoryDocumentUlidActor($permission);
            $record = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid pada setiap baris dan filter id eksak tetap berfungsi', function () use ($model, $path, $permission) {
            inventoryDocumentUlidActor($permission);
            $record = inventoryDocumentUlidDraft($model);
            $other = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);

            $ids = collect(getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk()->json('data'))->pluck('id')->all();

            expect($ids)->toBe([$record->id])
                ->and(in_array($other->id, $ids, true))->toBeFalse();
        });

        test('user tanpa permission ditolak 403 pada index dan show ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = inventoryDocumentUlidDraft($model);

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
            putJson("/api/{$path}/{$record->ulid}", ['notes' => 'X'])->assertForbidden();
        });

        test('down lalu up migrasi menghapus dan mengisi ulang kolom ulid secara idempoten', function () use ($model, $table) {
            $record = $model::factory()->create();
            $migration = require base_path('database/migrations/2026_12_31_000019_add_ulid_to_inventory_document_tables.php');

            $migration->down();

            expect(Schema::hasColumn($table, 'ulid'))->toBeFalse();

            $migration->up();

            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');
            $ulid = DB::table($table)->where('id', $record->id)->value('ulid');

            expect($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue()
                ->and($ulid)->toBeString()->toHaveLength(26)->and($ulid)->toBe(strtolower($ulid));

            $migration->up();

            expect(DB::table($table)->where('id', $record->id)->value('ulid'))->toBe($ulid);
        });
    });
}

foreach (['stock-adjustments' => [StockAdjustment::class, 'stock_adjustment'], 'stock-transfers' => [StockTransfer::class, 'stock_transfer']] as $path => [$model, $permission]) {
    test("ulid {$path} milik perusahaan lain ditolak 403 untuk show update destroy", function () use ($model, $path, $permission) {
        inventoryDocumentUlidActor($permission);
        $foreign = $model::factory()->create([
            'status' => 'draft',
            'notes' => null,
            'company_id' => Company::factory()->create()->id,
        ]);

        getJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/{$path}/{$foreign->ulid}", ['notes' => 'Diubah'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($model::query()->whereKey($foreign->id)->value('notes'))->toBeNull();
    });

    test("sub-route items {$path} milik perusahaan lain ditolak 403 untuk get dan sync", function () use ($model, $path, $permission) {
        inventoryDocumentUlidActor($permission);
        $foreign = $model::factory()->create([
            'status' => 'draft',
            'notes' => null,
            'company_id' => Company::factory()->create()->id,
        ]);

        getJson("/api/{$path}/{$foreign->ulid}/items")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/{$path}/{$foreign->ulid}/items", ['items' => []])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test("lookup koleksi {$path}?id= tidak membocorkan id milik perusahaan lain", function () use ($model, $path, $permission) {
        config(['ulid.numeric_route_fallback' => false]);
        inventoryDocumentUlidActor($permission);
        $foreign = $model::factory()->create([
            'status' => 'draft',
            'company_id' => Company::factory()->create()->id,
        ]);

        expect(getJson("/api/{$path}?id={$foreign->id}&per_page=50")->assertOk()->json('data'))->toBe([]);
    });
}

test('FK payload dokumen inventory tetap id numerik dan ulid tidak dipakai sebagai FK', function () {
    inventoryDocumentUlidActor('stock_transfer');
    $transfer = inventoryDocumentUlidDraft(StockTransfer::class);
    $warehouse = Warehouse::factory()->create();

    putJson("/api/stock-transfers/{$transfer->ulid}", ['to_warehouse_id' => $warehouse->id])
        ->assertOk()
        ->assertJsonPath('data.to_warehouse.id', $warehouse->id);

    putJson("/api/stock-transfers/{$transfer->ulid}", ['to_warehouse_id' => $warehouse->ulid ?? 'bukan-id'])
        ->assertUnprocessable();
});

test('NotificationTargetUrlUlidMigrator tetap idempoten dan tidak merusak target_url dokumen inventory', function () {
    $transfer = inventoryDocumentUlidDraft(StockTransfer::class);
    $notificationId = (string) Str::uuid();
    $url = "/stock-transfers/{$transfer->id}";

    DB::table('notifications')->insert([
        'id' => $notificationId,
        'type' => 'App\\Notifications\\GenericAppNotification',
        'notifiable_type' => 'App\\Models\\User',
        'notifiable_id' => 1,
        'data' => json_encode(['target_url' => $url], JSON_UNESCAPED_SLASHES),
        'dedupe_key' => 'ulid-inventory-' . $notificationId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    NotificationTargetUrlUlidMigrator::migrate();
    NotificationTargetUrlUlidMigrator::migrate();

    $stored = json_decode((string) DB::table('notifications')->where('id', $notificationId)->value('data'), true)['target_url'];

    // Tidak ada halaman detail SPA untuk dokumen inventory (modal di halaman daftar), jadi tidak dikonversi.
    expect($stored)->toBe($url);
});
