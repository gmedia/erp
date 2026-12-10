<?php

use App\Listeners\DispatchGenericNotification;
use App\Models\ApPayment;
use App\Models\ApprovalRequest;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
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
function p2pUlidCases(): array
{
    return [
        'purchase-requests' => [PurchaseRequest::class, 'purchase_requests', 'purchase-requests', 'purchase_request', ['status' => 'draft']],
        'purchase-orders' => [PurchaseOrder::class, 'purchase_orders', 'purchase-orders', 'purchase_order', ['status' => 'draft']],
        'goods-receipts' => [GoodsReceipt::class, 'goods_receipts', 'goods-receipts', 'goods_receipt', ['status' => 'draft', 'confirmed_by' => null, 'confirmed_at' => null]],
        'supplier-bills' => [SupplierBill::class, 'supplier_bills', 'supplier-bills', 'supplier_bill', ['status' => 'draft']],
        'supplier-returns' => [SupplierReturn::class, 'supplier_returns', 'supplier-returns', 'supplier_return', ['status' => 'draft']],
        'ap-payments' => [ApPayment::class, 'ap_payments', 'ap-payments', 'ap_payment', ['status' => 'draft']],
    ];
}

function p2pUlidActor(string $permission, bool $withWrite = true): void
{
    $permissions = $withWrite
        ? [$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]
        : [$permission];

    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);
}

foreach (p2pUlidCases() as $label => [$model, $table, $path, $permission, $state]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission, $state) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table, $state) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create($state);

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission, $state) {
            p2pUlidActor($permission);
            $record = $model::factory()->create($state);

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('destroy dokumen draft lewat ulid berhasil', function () use ($model, $path, $permission, $state) {
            p2pUlidActor($permission);
            $record = $model::factory()->create($state);

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission, $state) {
            config(['ulid.numeric_route_fallback' => false]);
            p2pUlidActor($permission);
            $record = $model::factory()->create($state);

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            putJson("/api/{$path}/{$record->id}", ['notes' => 'Catatan'])->assertNotFound();
            deleteJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission, $state) {
            config(['ulid.numeric_route_fallback' => true]);
            p2pUlidActor($permission);
            $record = $model::factory()->create($state);

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid dan lookup koleksi ?id= tanpa path numerik', function () use ($model, $path, $permission, $state) {
            config(['ulid.numeric_route_fallback' => false]);
            p2pUlidActor($permission);
            $record = $model::factory()->create($state);
            $other = $model::factory()->create($state);

            $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();

            expect(collect($response->json('data'))->pluck('id')->all())->toContain($record->id)->not->toContain($other->id)
                ->and(collect($response->json('data'))->firstWhere('id', $record->id)['ulid'])->toBe($record->ulid);
        });

        test('ulid milik perusahaan lain ditolak 403 untuk show update destroy', function () use ($model, $path, $permission, $state) {
            p2pUlidActor($permission);
            $foreign = $model::factory()->create($state + ['company_id' => Company::factory()->create()->id]);

            getJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
            putJson("/api/{$path}/{$foreign->ulid}", ['notes' => 'Diubah'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
            deleteJson("/api/{$path}/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

            expect($model::query()->whereKey($foreign->id)->exists())->toBeTrue();
        });

        test('tanpa permission ditolak 403 walau ulid valid', function () use ($model, $path, $state) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = $model::factory()->create($state);

            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
            deleteJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });

        test('tanpa permission edit/delete ditolak 403 walau punya izin baca', function () use ($model, $path, $permission, $state) {
            p2pUlidActor($permission, withWrite: false);
            $record = $model::factory()->create($state);

            getJson("/api/{$path}/{$record->ulid}")->assertOk();
            putJson("/api/{$path}/{$record->ulid}", ['notes' => 'Diubah'])->assertForbidden();
            deleteJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });
    });
}

test('PUT dokumen pembelian lewat ulid memperbarui catatan', function () {
    p2pUlidActor('purchase_order');
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    putJson("/api/purchase-orders/{$order->ulid}", ['notes' => 'Catatan Diperbarui'])
        ->assertOk()
        ->assertJsonPath('data.ulid', $order->ulid)
        ->assertJsonPath('data.notes', 'Catatan Diperbarui');
});

test('route item-options PO dan GR memakai ulid dan menolak id numerik saat fallback nonaktif', function () {
    config(['ulid.numeric_route_fallback' => false]);
    p2pUlidActor('purchase_order');
    p2pUlidActor('goods_receipt');
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order', 'goods_receipt']), ['*']);
    $order = PurchaseOrder::factory()->create(['status' => 'confirmed']);
    $receipt = GoodsReceipt::factory()->create(['status' => 'confirmed']);

    getJson("/api/purchase-orders/{$order->ulid}/item-options")->assertOk();
    getJson("/api/purchase-orders/{$order->id}/item-options")->assertNotFound();
    getJson("/api/goods-receipts/{$receipt->ulid}/item-options")->assertOk();
    getJson("/api/goods-receipts/{$receipt->id}/item-options")->assertNotFound();
});

test('entity-states dan riwayat approval PR dan PO ter-resolve lewat ulid', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order', 'purchase_request']), ['*']);

    foreach (['purchase_order' => PurchaseOrder::class, 'purchase_request' => PurchaseRequest::class] as $type => $model) {
        $document = $model::factory()->create(['status' => 'draft']);

        getJson("/api/entity-states/{$type}/{$document->ulid}/approvals")->assertOk();

        // Entitas ter-resolve lewat ulid: 404 yang tersisa hanya "tidak ada pipeline aktif" (DB tanpa seed),
        // bukan "entity_not_found".
        expect(getJson("/api/entity-states/{$type}/{$document->ulid}")->json('error_code'))
            ->not->toBe('entity_state.entity_not_found');
    }
});

test('notifikasi approval PR dan PO menautkan ke halaman detail ber-ulid', function () {
    $listener = new ReflectionMethod(DispatchGenericNotification::class, 'targetUrlFor');
    $instance = app(DispatchGenericNotification::class);

    $request = PurchaseRequest::factory()->create(['status' => 'draft']);
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    $urlFor = static fn (string $type, int $id): string => $listener->invoke($instance, new ApprovalRequest([
        'approvable_type' => $type,
        'approvable_id' => $id,
    ]));

    expect($urlFor(PurchaseRequest::class, $request->id))->toBe("/purchase-requests/{$request->ulid}")
        ->and($urlFor(PurchaseOrder::class, $order->id))->toBe("/purchase-orders/{$order->ulid}");
});

test('NotificationTargetUrlUlidMigrator mengonversi target_url dokumen P2P numerik menjadi ulid', function () {
    $user = createTestUserWithPermissions([]);
    $request = PurchaseRequest::factory()->create(['status' => 'draft']);
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);
    $receipt = GoodsReceipt::factory()->create(['status' => 'draft', 'confirmed_by' => null, 'confirmed_at' => null]);
    $bill = SupplierBill::factory()->create(['status' => 'draft']);
    $payment = ApPayment::factory()->create(['status' => 'draft']);
    $supplierReturn = SupplierReturn::factory()->create(['status' => 'draft']);

    $urls = [
        "/purchase-requests/{$request->id}" => "/purchase-requests/{$request->ulid}",
        "/purchase-orders/{$order->id}" => "/purchase-orders/{$order->ulid}",
        "/goods-receipts/{$receipt->id}" => "/goods-receipts/{$receipt->ulid}",
        "/supplier-bills/{$bill->id}" => "/supplier-bills/{$bill->ulid}",
        "/ap-payments/{$payment->id}" => "/ap-payments/{$payment->ulid}",
        "/supplier-returns/{$supplierReturn->id}" => "/supplier-returns/{$supplierReturn->ulid}",
    ];

    foreach (array_keys($urls) as $url) {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\GenericNotification',
            'notifiable_type' => $user::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['target_url' => $url], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-p2p-' . Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(count($urls));

    $converted = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    expect($converted)->toEqualCanonicalizing(array_values($urls));
});
