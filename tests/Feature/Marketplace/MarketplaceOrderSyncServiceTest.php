<?php

use App\Actions\Marketplace\ImportMarketplaceOrderAction;
use App\Actions\SalesOrders\GenerateSalesOrderNumberAction;
use App\Actions\SalesOrders\StoreSalesOrderAction;
use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Services\Marketplace\MarketplaceOrderSyncService;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\FakeMarketplaceAdapter;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @param  array<string, mixed>  $connectionOverrides
 * @param  array<string, mixed>  $productOverrides
 * @return array{0: Company, 1: Branch, 2: MarketplaceConnection, 3: Product, 4: MarketplaceProductMapping}
 */
function marketplaceOrderWorld(array $connectionOverrides = [], array $productOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $connection = MarketplaceConnection::factory()->forBranch($branch)->create(array_merge([
        'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
        'name' => 'Toko ' . uniqid(),
    ], $connectionOverrides));
    $product = Product::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'selling_price' => 150000,
    ], $productOverrides));
    $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create([
        'product_id' => $product->id,
        'external_product_id' => 'MP-0001',
        'external_sku' => 'SKU-0001',
    ]);

    return [$company, $branch, $connection, $product, $mapping];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function marketplaceOrderPayload(array $overrides = []): array
{
    return array_merge([
        'external_order_id' => 'ORD-2027-0001',
        'external_status' => 'paid',
        'ordered_at' => '2027-03-05',
        'customer' => [
            'external_customer_id' => 'CUST-001',
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@example.com',
            'phone' => '081234567890',
            'address' => 'Jl. Merdeka No. 1',
        ],
        'items' => [[
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
            'description' => 'Produk Contoh',
            'quantity' => 2,
            'unit_price' => 150000,
        ]],
    ], $overrides);
}

function marketplaceOrderBindAdapter(string $provider, MarketplaceAdapter $adapter): void
{
    $manager = app(MarketplaceAdapterManager::class);
    $manager->extend($provider, fn (Container $container): MarketplaceAdapter => $adapter);
    app()->instance(MarketplaceAdapterManager::class, $manager);
}

describe('MarketplaceOrderSyncService', function () {
    it('membuat pemetaan, pelanggan, sales order, dan item dari pesanan kanonis', function () {
        [$company, $branch, $connection, $product] = marketplaceOrderWorld();
        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload());

        $order = SalesOrder::query()->with('items')->findOrFail($mapping->sales_order_id);
        $customer = Customer::query()->findOrFail($order->customer_id);
        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($mapping->marketplace_connection_id)->toBe($connection->id)
            ->and($mapping->external_order_id)->toBe('ORD-2027-0001')
            ->and($mapping->external_status)->toBe('paid')
            ->and($mapping->synced_at)->not->toBeNull()
            ->and($mapping->metadata['source'])->toBe(MarketplaceOrderSyncService::SOURCE_WEBHOOK)
            ->and($order->company_id)->toBe($company->id)
            ->and($order->branch_id)->toBe($branch->id)
            ->and($order->status)->toBe(SalesOrder::STATUS_DRAFT)
            ->and($order->order_date->toDateString())->toBe('2027-03-05')
            ->and($order->notes)->toContain('ORD-2027-0001')
            ->and($order->subtotal)->toBe('300000.00')
            ->and($order->grand_total)->toBe('300000.00')
            ->and($order->items)->toHaveCount(1)
            ->and($order->items->first()->product_id)->toBe($product->id)
            ->and($order->items->first()->description)->toBe('Produk Contoh')
            ->and($order->items->first()->quantity)->toBe('2.00')
            ->and($order->items->first()->unit_price)->toBe('150000.00')
            ->and($customer->branch_id)->toBe($branch->id)
            ->and($customer->email)->toBe('budi.santoso@example.com')
            ->and($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($log->entity_type)->toBe('order')
            ->and($log->entity_id)->toBe($mapping->id)
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_SUCCESS)
            ->and($connection->fresh()->last_synced_at)->not->toBeNull();
    });

    it('idempoten untuk external_order_id yang sama dan memakai ulang pelanggan berdasarkan email', function () {
        [, , $connection] = marketplaceOrderWorld();
        $service = app(MarketplaceOrderSyncService::class);

        $first = $service->ingest($connection, marketplaceOrderPayload());
        $second = $service->ingest($connection, marketplaceOrderPayload(['external_status' => 'shipped']));
        $third = $service->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-2027-0002',
            'external_status' => 'paid',
        ]));

        $order = SalesOrder::query()->with('items')->findOrFail($first->sales_order_id);

        expect($first->id)->toBe($second->id)
            ->and($second->external_status)->toBe('shipped')
            ->and($second->sales_order_id)->toBe($first->sales_order_id)
            ->and($third->sales_order_id)->not->toBe($first->sales_order_id)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(2)
            ->and(SalesOrder::query()->count())->toBe(2)
            ->and(Customer::query()->count())->toBe(1)
            ->and($order->items)->toHaveCount(1);
    });

    it('tidak membuat sales order bila semua item belum terpetakan lalu menautkan saat pemetaan tersedia', function () {
        [, , $connection, $product] = marketplaceOrderWorld();
        $service = app(MarketplaceOrderSyncService::class);
        $payload = marketplaceOrderPayload([
            'items' => [[
                'external_product_id' => 'MP-BELUM-ADA',
                'external_sku' => 'SKU-BELUM-ADA',
                'quantity' => 1,
                'unit_price' => 50000,
            ]],
        ]);

        $mapping = $service->ingest($connection, $payload);
        $failedLog = MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_FAILED)->firstOrFail();

        expect($mapping->sales_order_id)->toBeNull()
            ->and($mapping->metadata['unmapped_items'])->toHaveCount(1)
            ->and($mapping->metadata['unmapped_items'][0]['reason'])->toBe('unmapped')
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and($failedLog->message)->toContain('No mapped products');

        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-BELUM-ADA',
            'external_sku' => 'SKU-BELUM-ADA',
        ]);

        $retried = $service->ingest($connection, $payload);

        expect($retried->id)->toBe($mapping->id)
            ->and($retried->sales_order_id)->not->toBeNull()
            ->and(SalesOrder::query()->count())->toBe(1)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1);
    });

    it('menolak koneksi nonaktif dengan pesan jelas tanpa menulis data', function () {
        [, , $connection] = marketplaceOrderWorld();
        $connection->update(['is_active' => false]);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload()))
            ->toThrow(MarketplaceSyncException::class, 'is inactive');

        expect(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('menolak provider tanpa adapter dengan pesan jelas tanpa menulis data', function () {
        [, , $connection] = marketplaceOrderWorld([
            'provider' => MarketplaceConnection::PROVIDER_OTHER,
            'name' => 'Toko Tanpa Adapter ' . uniqid(),
        ]);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingestWebhookPayload($connection, ['event' => 'order']))
            ->toThrow(MarketplaceSyncException::class, 'Unsupported marketplace adapter [other].');

        expect(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->count())->toBe(0);
    });

    it('menandai item yang produknya milik perusahaan lain sebagai tidak terpetakan', function () {
        [, , $connection] = marketplaceOrderWorld();
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $foreignProduct = Product::factory()->create(['branch_id' => $otherBranch->id]);
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $foreignProduct->id,
            'external_product_id' => 'MP-ASING',
            'external_sku' => 'SKU-ASING',
        ]);

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-ASING-001',
            'items' => [[
                'external_product_id' => 'MP-ASING',
                'external_sku' => 'SKU-ASING',
                'quantity' => 1,
                'unit_price' => 50000,
            ]],
        ]));

        expect($mapping->sales_order_id)->toBeNull()
            ->and($mapping->metadata['unmapped_items'][0]['reason'])->toBe('product_company_mismatch')
            ->and(SalesOrder::query()->count())->toBe(0);
    });

    it('menormalkan company_id null produk legacy ke perusahaan default saat memetakan item', function () {
        $defaultCompany = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
            ?? Company::factory()->create(['is_default' => true]);
        $defaultBranch = Branch::factory()->create(['company_id' => $defaultCompany->id]);
        $defaultConnection = MarketplaceConnection::factory()->forBranch($defaultBranch)->create([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Default ' . uniqid(),
        ]);
        $legacyDefaultProduct = Product::factory()->create([
            'branch_id' => $defaultBranch->id,
            'selling_price' => 150000,
        ]);
        $legacyDefaultProduct->forceFill(['company_id' => null])->save();
        MarketplaceProductMapping::factory()->forConnection($defaultConnection)->create([
            'product_id' => $legacyDefaultProduct->id,
            'external_product_id' => 'MP-DEFAULT-NULL',
            'external_sku' => 'SKU-DEFAULT-NULL',
        ]);

        $defaultMapping = app(MarketplaceOrderSyncService::class)->ingest($defaultConnection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-DEFAULT-NULL-001',
            'items' => [[
                'external_product_id' => 'MP-DEFAULT-NULL',
                'external_sku' => 'SKU-DEFAULT-NULL',
                'quantity' => 1,
                'unit_price' => 150000,
            ]],
        ]));

        expect($defaultMapping->sales_order_id)->not->toBeNull();

        $otherCompany = Company::factory()->create(['is_default' => false]);
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $otherConnection = MarketplaceConnection::factory()->forBranch($otherBranch)->create([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Lain ' . uniqid(),
        ]);
        $legacyForeignProduct = Product::factory()->create([
            'branch_id' => $otherBranch->id,
            'selling_price' => 150000,
        ]);
        $legacyForeignProduct->forceFill(['company_id' => null])->save();
        MarketplaceProductMapping::factory()->forConnection($otherConnection)->create([
            'product_id' => $legacyForeignProduct->id,
            'external_product_id' => 'MP-FOREIGN-NULL',
            'external_sku' => 'SKU-FOREIGN-NULL',
        ]);

        $foreignMapping = app(MarketplaceOrderSyncService::class)->ingest($otherConnection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-FOREIGN-NULL-001',
            'items' => [[
                'external_product_id' => 'MP-FOREIGN-NULL',
                'external_sku' => 'SKU-FOREIGN-NULL',
                'quantity' => 1,
                'unit_price' => 150000,
            ]],
        ]));

        expect($foreignMapping->sales_order_id)->toBeNull()
            ->and($foreignMapping->metadata['unmapped_items'][0]['reason'])->toBe('product_company_mismatch');
    });

    it('menjalankan impor lewat ImportMarketplaceOrderAction', function () {
        [, , $connection] = marketplaceOrderWorld();
        $mapping = app(ImportMarketplaceOrderAction::class)->execute($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-ACTION-001',
        ]));

        expect($mapping->sales_order_id)->not->toBeNull()
            ->and($mapping->metadata['source'])->toBe(MarketplaceOrderSyncService::SOURCE_MANUAL);
    });
});

describe('MarketplaceOrderSyncService cabang kesalahan dan normalisasi', function () {
    it('mencatat kegagalan parse webhook adapter dan membungkus exception', function () {
        [, , $connection] = marketplaceOrderWorld();
        $adapter = new FakeMarketplaceAdapter;
        $adapter->parseOrderWebhookException = new RuntimeException('Malformed payload');
        marketplaceOrderBindAdapter(MarketplaceConnection::PROVIDER_SHOPEE, $adapter);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingestWebhookPayload($connection, ['raw' => 'x']))
            ->toThrow(MarketplaceSyncException::class, 'Failed to parse marketplace order webhook: Malformed payload');

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('Failed to parse marketplace webhook: Malformed payload')
            ->and($log->payload['source'])->toBe(MarketplaceOrderSyncService::SOURCE_WEBHOOK)
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0);
    });

    it('melewati entri non-array dan pesanan tidak valid dalam batch', function () {
        [, , $connection] = marketplaceOrderWorld();

        $mappings = app(MarketplaceOrderSyncService::class)->ingestMany($connection, [
            'bukan-array',
            ['external_order_id' => ''],
            marketplaceOrderPayload(['external_order_id' => 'ORD-BATCH-001']),
        ], MarketplaceOrderSyncService::SOURCE_PULL);

        $failedMessages = MarketplaceSyncLog::query()
            ->where('status', MarketplaceSyncLog::STATUS_FAILED)
            ->pluck('message')
            ->all();
        $successLog = MarketplaceSyncLog::query()
            ->where('status', MarketplaceSyncLog::STATUS_SUCCESS)
            ->firstOrFail();

        expect($mappings)->toHaveCount(1)
            ->and($mappings[0]->external_order_id)->toBe('ORD-BATCH-001')
            ->and($mappings[0]->metadata['source'])->toBe(MarketplaceOrderSyncService::SOURCE_PULL)
            ->and($failedMessages)->toContain(
                'Marketplace order payload must be an array.',
                'Marketplace order requires a valid external_order_id (1-255 chars).',
            )
            ->and($successLog->payload['source'])->toBe(MarketplaceOrderSyncService::SOURCE_PULL)
            ->and(SalesOrder::query()->count())->toBe(1);
    });

    it('menolak baris koneksi yang hilang di dalam transaksi', function () {
        $service = app(MarketplaceOrderSyncService::class);
        $ghost = new MarketplaceConnection([
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Koneksi Hantu',
            'is_active' => true,
        ]);
        $ghost->setAttribute('id', 999999999);

        $method = new ReflectionMethod($service, 'syncWithinTransaction');
        $method->setAccessible(true);

        expect(fn () => $method->invoke($service, $ghost, [], MarketplaceOrderSyncService::SOURCE_MANUAL))
            ->toThrow(MarketplaceSyncException::class, 'Marketplace connection not found.');
    });

    it('menolak koneksi yang dinonaktifkan di baris terkunci saat transaksi', function () {
        [, , $connection] = marketplaceOrderWorld();
        MarketplaceConnection::query()->whereKey($connection->getKey())->update(['is_active' => false]);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-STALE-001',
        ])))->toThrow(MarketplaceSyncException::class, 'is inactive');

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('is inactive')
            ->and($log->payload['external_order_id'])->toBe('ORD-STALE-001')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0);
    });

    it('membungkus kegagalan tak terduga saat menyimpan sales order', function () {
        [, , $connection] = marketplaceOrderWorld();
        $this->mock(StoreSalesOrderAction::class)
            ->shouldReceive('execute')
            ->andThrow(new RuntimeException('Sales order store exploded'));

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-FAIL-001',
        ])))->toThrow(
            MarketplaceSyncException::class,
            'Failed to import marketplace order [ORD-FAIL-001]: Sales order store exploded',
        );

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('Sales order store exploded')
            ->and($log->payload['external_order_id'])->toBe('ORD-FAIL-001')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(SalesOrder::query()->count())->toBe(0);
    });

    it('membuat pemetaan gagal saat pesanan tidak memiliki item', function () {
        [, , $connection] = marketplaceOrderWorld();
        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-EMPTY-001',
            'items' => [],
        ]));

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($mapping->sales_order_id)->toBeNull()
            ->and($mapping->metadata['unmapped_items'])->toBe([])
            ->and($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('No mapped products')
            ->and(SalesOrder::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0);
    });

    it('memetakan item hanya dari SKU dan memakai harga katalog bila unit_price kosong', function () {
        [, , $connection, $product] = marketplaceOrderWorld();

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-SKU-001',
            'items' => [[
                'external_sku' => ' SKU-0001 ',
                'quantity' => ' 2 ',
            ]],
        ]));

        $order = SalesOrder::query()->with('items')->findOrFail($mapping->sales_order_id);
        $item = $order->items->first();

        expect($item->product_id)->toBe($product->id)
            ->and($item->quantity)->toBe('2.00')
            ->and($item->unit_price)->toBe('150000.00')
            ->and($item->price_source)->toBe(SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT)
            ->and($item->description)->toBe($product->name);
    });

    it('melewati kuantitas tidak valid, membatasi harga negatif, dan menormalkan tipe nilai', function () {
        [, , $connection, $product] = marketplaceOrderWorld();

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-MIX-001',
            'items' => [
                ['external_product_id' => 'MP-0001', 'quantity' => 1, 'unit_price' => -50000, 'description' => 12345],
                ['external_product_id' => 'MP-0001', 'quantity' => 0],
                ['external_product_id' => 'MP-0001', 'quantity' => ['satu']],
                ['external_product_id' => 'MP-0001', 'quantity' => 'abc'],
            ],
        ]));

        $order = SalesOrder::query()->with('items')->findOrFail($mapping->sales_order_id);
        $item = $order->items->first();

        expect($order->items)->toHaveCount(1)
            ->and($item->product_id)->toBe($product->id)
            ->and($item->description)->toBe('12345')
            ->and($item->unit_price)->toBe('0.00')
            ->and($item->price_source)->toBe(SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE)
            ->and($mapping->metadata['unmapped_items'])->toHaveCount(3)
            ->and(array_column($mapping->metadata['unmapped_items'], 'reason'))->toBe([
                'invalid_quantity',
                'invalid_quantity',
                'invalid_quantity',
            ]);
    });

    it('memakai ulang pelanggan cabang berdasarkan nomor telepon saat email kosong', function () {
        [, $branch, $connection] = marketplaceOrderWorld();
        $existing = Customer::factory()->create([
            'branch_id' => $branch->id,
            'email' => 'pelanggan.telepon@example.com',
            'phone' => '081111111111',
        ]);

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-PHONE-001',
            'customer' => [
                'external_customer_id' => 'CUST-PHONE-001',
                'name' => 'Pelanggan Telepon',
                'phone' => '081111111111',
                'address' => 'Jl. Telepon No. 1',
            ],
        ]));

        $order = SalesOrder::query()->findOrFail($mapping->sales_order_id);

        expect($order->customer_id)->toBe($existing->id)
            ->and(Customer::query()->count())->toBe(1);
    });

    it('memakai email asli walau sudah dipakai pelanggan perusahaan lain', function () {
        [$company, $branch, $connection] = marketplaceOrderWorld();
        $foreign = Customer::factory()->create(['email' => 'budi.santoso@example.com', 'company_id' => Company::factory()->create()->id]);

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload());
        $customer = SalesOrder::query()->findOrFail($mapping->sales_order_id)->customer;

        expect($customer->id)->not->toBe($foreign->id)
            ->and($customer->only(['email', 'company_id', 'branch_id']))
            ->toBe(['email' => 'budi.santoso@example.com', 'company_id' => $company->id, 'branch_id' => $branch->id]);
    });

    it('memakai email sintetis bila email dipakai cabang lain, dan tetap memakainya setelah email asli bebas', function () {
        [$company, , $connection] = marketplaceOrderWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $sameEmail = Customer::factory()->create(['email' => 'budi.santoso@example.com', 'branch_id' => $otherBranch->id]);
        $service = app(MarketplaceOrderSyncService::class);
        $customerOf = fn (MarketplaceOrderMapping $mapping): Customer => SalesOrder::query()->findOrFail($mapping->sales_order_id)->customer;

        $customer = $customerOf($service->ingest($connection, marketplaceOrderPayload()));
        expect($customer->email)->toEndWith('@marketplace.invalid');

        // Pelanggan lama yang emailnya dulu disintetis karena dipakai perusahaan lain tidak boleh digandakan.
        $sameEmail->delete();
        $next = $customerOf($service->ingest($connection, marketplaceOrderPayload(['external_order_id' => 'ORD-2027-0002'])));
        expect($next->id)->toBe($customer->id);
    });

    it('membuat dan memakai ulang pelanggan dengan email sintetis saat email dan telepon kosong', function () {
        [, , $connection] = marketplaceOrderWorld();
        $service = app(MarketplaceOrderSyncService::class);
        $customerData = [
            'external_customer_id' => 'CUST-SYNTH-001',
            'name' => 'Pelanggan Tanpa Kontak',
        ];

        $first = $service->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-SYNTH-001',
            'customer' => $customerData,
        ]));
        $firstOrder = SalesOrder::query()->findOrFail($first->sales_order_id);
        $customer = Customer::query()->findOrFail($firstOrder->customer_id);

        expect($customer->email)->toStartWith('marketplace-' . $connection->ulid . '-')
            ->and($customer->email)->toEndWith('@marketplace.invalid')
            ->and($customer->phone)->toBeNull()
            ->and($customer->address)->toBe('-');

        $second = $service->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-SYNTH-002',
            'customer' => $customerData,
        ]));
        $secondOrder = SalesOrder::query()->findOrFail($second->sales_order_id);

        expect($secondOrder->customer_id)->toBe($customer->id)
            ->and(Customer::query()->count())->toBe(1);
    });

    it('menormalkan field pelanggan datar, tanggal DateTimeInterface, catatan, dan id numerik', function () {
        [, $branch, $connection] = marketplaceOrderWorld();
        $orderedAt = Carbon::parse('2027-04-01 10:30:00');

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, [
            'external_order_id' => 20270401,
            'external_status' => 'paid',
            'ordered_at' => $orderedAt,
            'notes' => 'Kirim pada jam kerja',
            'metadata' => 'diabaikan',
            'external_customer_id' => 'CUST-FLAT-001',
            'customer_name' => 'Dewi Lestari',
            'customer_email' => 'dewi.lestari@example.com',
            'customer_phone' => '081333333333',
            'customer_address' => 'Jl. Flamboyan No. 3',
            'items' => [[
                'external_product_id' => 'MP-0001',
                'quantity' => 1,
                'unit_price' => 150000,
            ]],
        ]);

        $order = SalesOrder::query()->with('items')->findOrFail($mapping->sales_order_id);
        $customer = Customer::query()->findOrFail($order->customer_id);

        expect($mapping->external_order_id)->toBe('20270401')
            ->and($mapping->metadata['external'])->toBe([])
            ->and($order->order_date->toDateString())->toBe('2027-04-01')
            ->and($order->notes)->toContain('Kirim pada jam kerja')
            ->and($customer->name)->toBe('Dewi Lestari')
            ->and($customer->email)->toBe('dewi.lestari@example.com')
            ->and($customer->phone)->toBe('081333333333')
            ->and($customer->address)->toBe('Jl. Flamboyan No. 3')
            ->and($customer->branch_id)->toBe($branch->id);
    });

    it('memakai waktu sekarang saat ordered_at tidak dapat diparse', function () {
        [, , $connection] = marketplaceOrderWorld();
        Carbon::setTestNow('2027-05-06 08:00:00');

        try {
            $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
                'external_order_id' => 'ORD-BADDATE-001',
                'ordered_at' => 'bukan-tanggal',
            ]));
        } finally {
            Carbon::setTestNow();
        }

        $order = SalesOrder::query()->findOrFail($mapping->sales_order_id);

        expect($order->order_date->toDateString())->toBe('2027-05-06');
    });

    it('menolak impor saat nomor sales order tidak dapat dialokasikan secara unik', function () {
        [, , $connection] = marketplaceOrderWorld();
        $service = app(MarketplaceOrderSyncService::class);
        $first = $service->ingest($connection, marketplaceOrderPayload(['external_order_id' => 'ORD-NUM-001']));
        $existingNumber = SalesOrder::query()->whereKey($first->sales_order_id)->value('order_number');

        $this->mock(GenerateSalesOrderNumberAction::class)
            ->shouldReceive('execute')
            ->andReturn($existingNumber);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-NUM-002',
        ])))->toThrow(
            MarketplaceSyncException::class,
            'Unable to allocate a unique sales order number for marketplace order.',
        );

        $latestLog = MarketplaceSyncLog::query()->orderByDesc('id')->firstOrFail();

        expect($latestLog->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($latestLog->message)->toContain('Unable to allocate a unique sales order number')
            ->and($latestLog->payload['external_order_id'])->toBe('ORD-NUM-002')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(1)
            ->and(SalesOrder::query()->count())->toBe(1);
    });

    it('menurunkan perusahaan dari cabang koneksi saat company_id kosong', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => null,
            'branch_id' => $branch->id,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Cabang ' . uniqid(),
        ]);
        $product = Product::factory()->create([
            'branch_id' => $branch->id,
            'selling_price' => 150000,
        ]);
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-BRANCH-001',
        ]));
        $order = SalesOrder::query()->findOrFail($mapping->sales_order_id);

        expect($order->company_id)->toBe($company->id)
            ->and($order->branch_id)->toBe($branch->id);
    });

    it('memakai perusahaan default dan cabang pertamanya saat koneksi tanpa cabang', function () {
        $defaultCompany = Company::query()->where('is_default', true)->firstOrFail();
        $branch = Branch::factory()->create(['company_id' => $defaultCompany->id]);
        $otherCompany = Company::factory()->create();
        Branch::factory()->create(['company_id' => $otherCompany->id]);
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => null,
            'branch_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Default ' . uniqid(),
        ]);
        $product = Product::factory()->create([
            'branch_id' => $branch->id,
            'selling_price' => 150000,
        ]);
        MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'product_id' => $product->id,
            'external_product_id' => 'MP-0001',
            'external_sku' => 'SKU-0001',
        ]);

        $mapping = app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-DEFAULT-001',
        ]));
        $order = SalesOrder::query()->findOrFail($mapping->sales_order_id);

        expect($order->company_id)->toBe($defaultCompany->id)
            ->and($order->branch_id)->toBe($branch->id);
    });

    it('menolak koneksi tanpa cabang dan perusahaan tanpa cabang tersedia', function () {
        $company = Company::factory()->create();
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Tanpa Cabang ' . uniqid(),
        ]);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-NOBRANCH-001',
        ])))->toThrow(
            MarketplaceSyncException::class,
            'has no branch and its company has no available branch.',
        );

        $log = MarketplaceSyncLog::query()->firstOrFail();

        expect($log->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($log->message)->toContain('has no branch')
            ->and(MarketplaceOrderMapping::query()->count())->toBe(0);
    });

    it('menolak koneksi yang cabangnya milik perusahaan lain', function () {
        $companyA = Company::factory()->create();
        $companyB = Company::factory()->create();
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branchB->id,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Mismatch ' . uniqid(),
        ]);

        expect(fn () => app(MarketplaceOrderSyncService::class)->ingest($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-MISMATCH-001',
        ])))->toThrow(
            MarketplaceSyncException::class,
            'branch does not belong to the connection company.',
        );

        expect(MarketplaceOrderMapping::query()->count())->toBe(0)
            ->and(MarketplaceSyncLog::query()->where('status', MarketplaceSyncLog::STATUS_FAILED)->count())->toBe(1);
    });

    it('menolak koneksi dengan branch_id yang tidak ada', function () {
        $company = Company::factory()->create();
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Branch Hilang ' . uniqid(),
        ]);
        $connection->setAttribute('branch_id', 999999999);

        $service = app(MarketplaceOrderSyncService::class);
        $method = new ReflectionMethod($service, 'resolveBranchId');
        $method->setAccessible(true);

        expect(fn () => $method->invoke($service, $connection, $company->id))
            ->toThrow(MarketplaceSyncException::class, 'has no branch and its company has no available branch.');
    });
});
