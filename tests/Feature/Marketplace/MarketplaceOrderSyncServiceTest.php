<?php

use App\Actions\Marketplace\ImportMarketplaceOrderAction;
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
use App\Services\Marketplace\MarketplaceOrderSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

    it('menjalankan impor lewat ImportMarketplaceOrderAction', function () {
        [, , $connection] = marketplaceOrderWorld();
        $mapping = app(ImportMarketplaceOrderAction::class)->execute($connection, marketplaceOrderPayload([
            'external_order_id' => 'ORD-ACTION-001',
        ]));

        expect($mapping->sales_order_id)->not->toBeNull()
            ->and($mapping->metadata['source'])->toBe(MarketplaceOrderSyncService::SOURCE_MANUAL);
    });
});
