<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\SalesOrder;
use Database\Seeders\DemoMarketplaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('marketplace');

/**
 * @return array{company: Company, branch: Branch, products: list<Product>, orders: list<SalesOrder>}
 */
function marketplaceDemoSetup(): array
{
    $company = Company::factory()->create([
        'name' => 'PT Sinar Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Kantor Jakarta',
    ]);

    $employee = Employee::factory()->create([
        'employee_id' => 'EMP-000001',
        'name' => 'Rina Kartika',
        'email' => 'rina.kartika@example.com',
    ]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    $productDefinitions = [
        'FG-FURN-001' => 'Meja Kerja Eksekutif',
        'FG-FURN-002' => 'Kursi Kantor Ergonomis',
        'EL-PER-001' => 'Mouse Wireless M170',
        'EL-PER-002' => 'Kabel HDMI 2 Meter',
    ];
    $products = [];

    foreach ($productDefinitions as $code => $name) {
        $products[] = Product::factory()->create([
            'code' => $code,
            'name' => $name,
            'branch_id' => null,
            'company_id' => $company->id,
            'selling_price' => 150000,
            'status' => 'active',
        ]);
    }

    $customer = Customer::factory()->create([
        'name' => 'PT Mitra Boga Nusantara',
        'branch_id' => $branch->id,
        'status' => 'active',
    ]);
    $orders = [];

    for ($index = 1; $index <= 4; $index++) {
        $orders[] = SalesOrder::factory()->create([
            'order_number' => sprintf('SO-2026-%06d', $index),
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'company_id' => $company->id,
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'products' => $products,
        'orders' => $orders,
    ];
}

it('mengisi koneksi, pemetaan, dan log Marketplace demo yang realistis serta idempoten', function () {
    $world = marketplaceDemoSetup();

    $this->seed(DemoMarketplaceSeeder::class);

    $connectionCount = MarketplaceConnection::query()->count();
    $productMappingCount = MarketplaceProductMapping::query()->count();
    $orderMappingCount = MarketplaceOrderMapping::query()->count();
    $syncLogCount = MarketplaceSyncLog::query()->count();

    expect($connectionCount)->toBe(2)
        ->and($productMappingCount)->toBe(7)
        ->and($orderMappingCount)->toBe(5)
        ->and($syncLogCount)->toBe(11);

    $connections = MarketplaceConnection::query()->orderBy('provider')->get();
    $byProvider = $connections->keyBy('provider');

    expect($byProvider->keys()->sort()->values()->all())
        ->toBe([MarketplaceConnection::PROVIDER_SHOPEE, MarketplaceConnection::PROVIDER_TOKOPEDIA])
        ->and($connections->every(fn (MarketplaceConnection $connection): bool => $connection->company_id === $world['company']->id
            && $connection->branch_id === $world['branch']->id
            && $connection->is_active
            && $connection->last_synced_at !== null))
        ->toBeTrue();

    foreach ($connections as $connection) {
        expect(Str::isUlid($connection->ulid))->toBeTrue()
            ->and(strlen($connection->ulid))->toBe(26)
            ->and($connection->credentials)->toBeArray()
            ->and($connection->credentials)->not->toBeEmpty()
            ->and($connection->webhook_secret)->toBeString()
            ->and($connection->webhook_secret)->not->toBeEmpty()
            ->and($connection->toArray())->not->toHaveKey('credentials')
            ->and($connection->toArray())->not->toHaveKey('webhook_secret');

        $rawCredentials = DB::table('marketplace_connections')->where('id', $connection->id)->value('credentials');
        $rawSecret = DB::table('marketplace_connections')->where('id', $connection->id)->value('webhook_secret');

        expect($rawCredentials)->toBeString()
            ->and($rawSecret)->toBeString();

        foreach ($connection->credentials as $credential) {
            if (is_string($credential) && $credential !== '') {
                expect($rawCredentials)->not->toContain($credential);
            }
        }

        expect($rawSecret)->not->toContain((string) $connection->webhook_secret);
    }

    $productMappings = MarketplaceProductMapping::query()->with('product')->get();

    expect($productMappings->where('is_active', false))->toHaveCount(1)
        ->and($productMappings->pluck('product_id')->unique()->sort()->values()->all())
        ->toBe(collect($world['products'])->pluck('id')->sort()->values()->all());

    foreach ($productMappings as $mapping) {
        expect(Str::isUlid($mapping->ulid))->toBeTrue()
            ->and($mapping->product)->not->toBeNull()
            ->and($mapping->external_product_id)->not->toBeEmpty()
            ->and($mapping->external_sku)->not->toBeEmpty();
    }

    $orderMappings = MarketplaceOrderMapping::query()->get();

    expect($orderMappings->whereNotNull('sales_order_id'))->toHaveCount(4)
        ->and($orderMappings->whereNull('sales_order_id'))->toHaveCount(1)
        ->and($orderMappings->pluck('external_status')->unique()->sort()->values()->all())
        ->toBe(['delivered', 'paid', 'processing', 'shipped']);

    foreach ($orderMappings as $mapping) {
        expect(Str::isUlid($mapping->ulid))->toBeTrue()
            ->and($mapping->external_order_id)->not->toBeEmpty();

        if ($mapping->sales_order_id !== null) {
            expect(collect($world['orders'])->contains(fn (SalesOrder $order): bool => $order->id === $mapping->sales_order_id))
                ->toBeTrue()
                ->and($mapping->synced_at)->not->toBeNull();
        }
    }

    $logs = MarketplaceSyncLog::query()->get();

    expect($logs->pluck('status')->unique()->sort()->values()->all())
        ->toBe([
            MarketplaceSyncLog::STATUS_FAILED,
            MarketplaceSyncLog::STATUS_PENDING,
            MarketplaceSyncLog::STATUS_SUCCESS,
        ])
        ->and($logs->pluck('direction')->unique()->sort()->values()->all())
        ->toBe([
            MarketplaceSyncLog::DIRECTION_INBOUND,
            MarketplaceSyncLog::DIRECTION_OUTBOUND,
        ])
        ->and($logs->pluck('entity_type')->unique()->sort()->values()->all())
        ->toBe(['order', 'price', 'stock']);

    $texts = collect()
        ->merge($connections->pluck('name'))
        ->merge($logs->pluck('message')->filter()->values())
        ->merge($orderMappings->pluck('external_order_id'))
        ->merge($productMappings->pluck('external_product_id'))
        ->merge($productMappings->pluck('external_sku'));

    foreach ($texts as $text) {
        foreach (['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'] as $word) {
            expect(mb_strtolower((string) $text))->not->toContain($word);
        }
    }

    $this->seed(DemoMarketplaceSeeder::class);

    expect(MarketplaceConnection::query()->count())->toBe($connectionCount)
        ->and(MarketplaceProductMapping::query()->count())->toBe($productMappingCount)
        ->and(MarketplaceOrderMapping::query()->count())->toBe($orderMappingCount)
        ->and(MarketplaceSyncLog::query()->count())->toBe($syncLogCount);
});

it('tidak gagal saat prasyarat data demo belum tersedia', function () {
    $this->seed(DemoMarketplaceSeeder::class);

    expect(MarketplaceConnection::query()->count())->toBe(0)
        ->and(MarketplaceProductMapping::query()->count())->toBe(0)
        ->and(MarketplaceOrderMapping::query()->count())->toBe(0)
        ->and(MarketplaceSyncLog::query()->count())->toBe(0);
});
