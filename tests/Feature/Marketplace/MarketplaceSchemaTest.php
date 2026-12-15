<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Permission;
use App\Models\Product;
use App\Models\SalesOrder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('marketplace');

const MARKETPLACE_TABLES = [
    'marketplace_connections',
    'marketplace_product_mappings',
    'marketplace_order_mappings',
    'marketplace_sync_logs',
];

const MARKETPLACE_ULID_MODELS = [
    MarketplaceConnection::class,
    MarketplaceProductMapping::class,
    MarketplaceOrderMapping::class,
];

const MARKETPLACE_PERMISSION_NAMES = [
    'marketplace_connection',
    'marketplace_connection.create',
    'marketplace_connection.edit',
    'marketplace_connection.delete',
    'marketplace_connection.sync',
];

const MARKETPLACE_SCHEMA_MIGRATION = '2027_03_05_000001_create_marketplace_tables.php';

const MARKETPLACE_PERMISSION_MIGRATION = '2027_03_05_000002_add_marketplace_connection_permissions.php';

/**
 * Memuat instance migrasi anonim dari berkas, supaya up()/down() bisa diuji langsung.
 */
function marketplaceMigration(string $file): Migration
{
    return require database_path('migrations/' . $file);
}

describe('Skema Marketplace', function () {
    it('membuat keempat tabel marketplace', function () {
        foreach (MARKETPLACE_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue("{$table} harus ada");
        }
    });

    it('menambahkan kolom ulid unik pada koneksi dan pemetaan, tanpa ulid pada log sinkronisasi', function () {
        foreach (['marketplace_connections', 'marketplace_product_mappings', 'marketplace_order_mappings'] as $table) {
            expect(Schema::hasColumn($table, 'ulid'))->toBeTrue("{$table}.ulid harus ada");
        }

        expect(Schema::hasColumn('marketplace_sync_logs', 'ulid'))->toBeFalse();
    });

    it('memiliki kolom inti sesuai spesifikasi T6C-MKT-PR1', function () {
        $expected = [
            'marketplace_connections' => [
                'company_id', 'branch_id', 'provider', 'name', 'credentials', 'webhook_secret',
                'config', 'is_active', 'last_synced_at', 'created_at', 'updated_at',
            ],
            'marketplace_product_mappings' => [
                'marketplace_connection_id', 'product_id', 'external_product_id',
                'external_sku', 'is_active', 'created_at', 'updated_at',
            ],
            'marketplace_order_mappings' => [
                'marketplace_connection_id', 'sales_order_id', 'external_order_id',
                'external_status', 'metadata', 'synced_at', 'created_at', 'updated_at',
            ],
            'marketplace_sync_logs' => [
                'marketplace_connection_id', 'direction', 'entity_type', 'entity_id',
                'status', 'message', 'payload', 'created_at',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column} harus ada");
            }
        }

        expect(Schema::hasColumn('marketplace_sync_logs', 'updated_at'))->toBeFalse();
    });

    it('membuat indeks dan constraint unik pada kolom filter dan relasi utama', function () {
        expect(Schema::hasIndex('marketplace_connections', ['company_id', 'provider', 'name'], 'unique'))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_connections', ['company_id', 'provider', 'is_active']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_connections', ['branch_id']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_product_mappings', ['marketplace_connection_id', 'external_product_id'], 'unique'))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_product_mappings', ['marketplace_connection_id', 'is_active']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_product_mappings', ['product_id']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_order_mappings', ['marketplace_connection_id', 'external_order_id'], 'unique'))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_order_mappings', ['marketplace_connection_id', 'external_status']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_order_mappings', ['sales_order_id']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_sync_logs', ['marketplace_connection_id', 'status']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_sync_logs', ['entity_type', 'entity_id']))->toBeTrue()
            ->and(Schema::hasIndex('marketplace_sync_logs', ['created_at']))->toBeTrue();
    });

    it('menolak nama koneksi duplikat untuk perusahaan dan provider yang sama', function () {
        $company = Company::factory()->create();
        $connection = MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Utama',
        ]);

        expect(fn () => MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Utama',
        ]))->toThrow(QueryException::class);

        expect(MarketplaceConnection::factory()->create([
            'company_id' => $company->id,
            'provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA,
            'name' => 'Toko Utama',
        ])->exists)->toBeTrue();

        expect($connection->fresh())->not->toBeNull();
    });

    it('menolak external_product_id duplikat dalam satu koneksi namun mengizinkan lintas koneksi', function () {
        $connection = MarketplaceConnection::factory()->create();
        $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'external_product_id' => 'MP-0001',
        ]);

        expect(fn () => MarketplaceProductMapping::factory()->forConnection($connection)->create([
            'external_product_id' => 'MP-0001',
        ]))->toThrow(QueryException::class);

        $otherConnection = MarketplaceConnection::factory()->create();

        expect(MarketplaceProductMapping::factory()->forConnection($otherConnection)->create([
            'external_product_id' => 'MP-0001',
        ])->exists)->toBeTrue();

        expect($mapping->fresh())->not->toBeNull();
    });

    it('menolak external_order_id duplikat dalam satu koneksi namun mengizinkan lintas koneksi', function () {
        $connection = MarketplaceConnection::factory()->create();
        $mapping = MarketplaceOrderMapping::factory()->forConnection($connection)->create([
            'external_order_id' => 'ORD-0001',
        ]);

        expect(fn () => MarketplaceOrderMapping::factory()->forConnection($connection)->create([
            'external_order_id' => 'ORD-0001',
        ]))->toThrow(QueryException::class);

        $otherConnection = MarketplaceConnection::factory()->create();

        expect(MarketplaceOrderMapping::factory()->forConnection($otherConnection)->create([
            'external_order_id' => 'ORD-0001',
        ])->exists)->toBeTrue();

        expect($mapping->fresh())->not->toBeNull();
    });

    it('menghapus pemetaan dan log sinkronisasi saat koneksi induknya dihapus (cascade)', function () {
        $connection = MarketplaceConnection::factory()->create();
        $productMapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        $orderMapping = MarketplaceOrderMapping::factory()->forConnection($connection)->create();
        $syncLog = MarketplaceSyncLog::factory()->forConnection($connection)->create();

        $connection->delete();

        expect(MarketplaceProductMapping::query()->whereKey($productMapping->id)->exists())->toBeFalse()
            ->and(MarketplaceOrderMapping::query()->whereKey($orderMapping->id)->exists())->toBeFalse()
            ->and(MarketplaceSyncLog::query()->whereKey($syncLog->id)->exists())->toBeFalse();
    });

    it('menolak menghapus perusahaan dan cabang yang masih dipakai koneksi (restrictOnDelete)', function () {
        $branch = Branch::factory()->create();
        $connection = MarketplaceConnection::factory()->forBranch($branch)->create();

        expect(fn () => DB::table('companies')->where('id', $connection->company_id)->delete())
            ->toThrow(QueryException::class)
            ->and(fn () => DB::table('branches')->where('id', $branch->id)->delete())
            ->toThrow(QueryException::class);
    });

    it('menolak menghapus produk yang masih dipetakan dan melepas tautan sales order saat dihapus', function () {
        $product = Product::factory()->create();
        $mapping = MarketplaceProductMapping::factory()->create(['product_id' => $product->id]);

        expect(fn () => DB::table('products')->where('id', $product->id)->delete())
            ->toThrow(QueryException::class);

        $salesOrder = SalesOrder::factory()->create();
        $orderMapping = MarketplaceOrderMapping::factory()->forSalesOrder($salesOrder)->create();

        $salesOrder->delete();

        expect($orderMapping->fresh()->sales_order_id)->toBeNull()
            ->and($mapping->fresh())->not->toBeNull();
    });

    it('mengekspos konstanta provider, arah, dan status sebagai sumber kebenaran', function () {
        expect(MarketplaceConnection::PROVIDERS)->toBe(['shopee', 'tokopedia', 'lazada', 'tiktok_shop', 'other'])
            ->and(MarketplaceSyncLog::DIRECTIONS)->toBe(['inbound', 'outbound'])
            ->and(MarketplaceSyncLog::STATUSES)->toBe(['pending', 'success', 'failed']);
    });
});

describe('Rute ULID Marketplace', function () {
    it('memakai kolom ulid sebagai route key pada koneksi dan pemetaan', function () {
        foreach (MARKETPLACE_ULID_MODELS as $model) {
            expect((new $model)->getRouteKeyName())->toBe('ulid');
        }
    });

    it('mengisi ulid valid 26 karakter dan menyelesaikan route binding lewat ulid', function () {
        $connection = MarketplaceConnection::factory()->create();
        $productMapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        $orderMapping = MarketplaceOrderMapping::factory()->forConnection($connection)->create();

        foreach ([$connection, $productMapping, $orderMapping] as $model) {
            $class = $model::class;

            expect(Str::isUlid($model->ulid))->toBeTrue()
                ->and(strlen($model->ulid))->toBe(26)
                ->and($model->getRouteKey())->toBe($model->ulid)
                ->and((new $class)->resolveRouteBinding($model->ulid)?->is($model))->toBeTrue();
        }
    });
});

describe('Model Marketplace: relasi dan casts', function () {
    it('mendefinisikan relasi antar model marketplace', function () {
        $connection = new MarketplaceConnection;
        $productMapping = new MarketplaceProductMapping;
        $orderMapping = new MarketplaceOrderMapping;
        $syncLog = new MarketplaceSyncLog;

        expect($connection->company())->toBeInstanceOf(BelongsTo::class)
            ->and($connection->branch())->toBeInstanceOf(BelongsTo::class)
            ->and($connection->productMappings())->toBeInstanceOf(HasMany::class)
            ->and($connection->orderMappings())->toBeInstanceOf(HasMany::class)
            ->and($connection->syncLogs())->toBeInstanceOf(HasMany::class)
            ->and($productMapping->connection())->toBeInstanceOf(BelongsTo::class)
            ->and($productMapping->product())->toBeInstanceOf(BelongsTo::class)
            ->and($orderMapping->connection())->toBeInstanceOf(BelongsTo::class)
            ->and($orderMapping->salesOrder())->toBeInstanceOf(BelongsTo::class)
            ->and($syncLog->connection())->toBeInstanceOf(BelongsTo::class);
    });

    it('menghubungkan koneksi ke perusahaan, cabang, pemetaan, dan log', function () {
        $branch = Branch::factory()->create();
        $connection = MarketplaceConnection::factory()->forBranch($branch)->create();
        $productMapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        $orderMapping = MarketplaceOrderMapping::factory()->forConnection($connection)->create();
        $syncLog = MarketplaceSyncLog::factory()->forConnection($connection)->create();

        expect($connection->company->id)->toBe($branch->company_id)
            ->and($connection->branch->is($branch))->toBeTrue()
            ->and($connection->productMappings->pluck('id')->all())->toContain($productMapping->id)
            ->and($connection->orderMappings->pluck('id')->all())->toContain($orderMapping->id)
            ->and($connection->syncLogs->pluck('id')->all())->toContain($syncLog->id)
            ->and($productMapping->connection->is($connection))->toBeTrue()
            ->and($productMapping->product)->toBeInstanceOf(Product::class)
            ->and($orderMapping->connection->is($connection))->toBeTrue()
            ->and($syncLog->connection->is($connection))->toBeTrue();
    });

    it('menautkan pemetaan pesanan ke sales order ERP', function () {
        $salesOrder = SalesOrder::factory()->create();
        $mapping = MarketplaceOrderMapping::factory()->forSalesOrder($salesOrder)->create();

        expect($mapping->salesOrder->is($salesOrder))->toBeTrue();
    });

    it('mengenkripsi kredensial dan webhook secret di basis data namun mengembalikannya saat dibaca', function () {
        $credentials = ['api_key' => 'kunci-rahasia-123', 'api_secret' => 'rahasia-api-456'];
        $connection = MarketplaceConnection::factory()->create([
            'credentials' => $credentials,
            'webhook_secret' => 'whsec_rahasia_789',
        ]);

        $rawCredentials = DB::table('marketplace_connections')->where('id', $connection->id)->value('credentials');
        $rawSecret = DB::table('marketplace_connections')->where('id', $connection->id)->value('webhook_secret');

        expect($rawCredentials)->toBeString()
            ->and($rawCredentials)->not->toContain('kunci-rahasia-123')
            ->and($rawSecret)->toBeString()
            ->and($rawSecret)->not->toContain('whsec_rahasia_789')
            ->and($connection->fresh()->credentials)->toBe($credentials)
            ->and($connection->fresh()->webhook_secret)->toBe('whsec_rahasia_789');
    });

    it('menyembunyikan kredensial dan webhook secret dari serialisasi JSON', function () {
        $connection = MarketplaceConnection::factory()->create([
            'credentials' => ['api_key' => 'kunci-rahasia'],
            'webhook_secret' => 'whsec_rahasia',
        ]);

        expect($connection->toArray())->not->toHaveKey('credentials')
            ->and($connection->toArray())->not->toHaveKey('webhook_secret')
            ->and($connection->toJson())->not->toContain('kunci-rahasia')
            ->and($connection->toJson())->not->toContain('whsec_rahasia');
    });

    it('mengubah tipe kolom sesuai casts', function () {
        $connection = MarketplaceConnection::factory()->create([
            'is_active' => 1,
            'config' => ['sync_stock' => true, 'warehouse' => 'utama'],
            'last_synced_at' => '2026-12-15 09:00:00',
        ]);
        $orderMapping = MarketplaceOrderMapping::factory()->create([
            'metadata' => ['channel' => 'webhook'],
            'synced_at' => '2026-12-15 09:05:00',
        ]);
        $syncLog = MarketplaceSyncLog::factory()->create([
            'payload' => ['order_id' => 'ORD-1'],
        ]);

        $connection->refresh();
        $orderMapping->refresh();
        $syncLog->refresh();

        expect($connection->is_active)->toBeTrue()
            ->and($connection->config)->toBe(['sync_stock' => true, 'warehouse' => 'utama'])
            ->and($connection->last_synced_at)->toBeInstanceOf(Carbon::class)
            ->and($orderMapping->metadata)->toBe(['channel' => 'webhook'])
            ->and($orderMapping->synced_at)->toBeInstanceOf(Carbon::class)
            ->and($syncLog->payload)->toBe(['order_id' => 'ORD-1'])
            ->and($syncLog->created_at)->toBeInstanceOf(Carbon::class);
    });
});

describe('Factory Marketplace', function () {
    it('membuat koneksi dengan provider dan state yang benar', function () {
        $shopee = MarketplaceConnection::factory()->shopee()->create();
        $tokopedia = MarketplaceConnection::factory()->tokopedia()->create();
        $inactive = MarketplaceConnection::factory()->inactive()->create();

        expect($shopee->provider)->toBe(MarketplaceConnection::PROVIDER_SHOPEE)
            ->and($tokopedia->provider)->toBe(MarketplaceConnection::PROVIDER_TOKOPEDIA)
            ->and($inactive->is_active)->toBeFalse()
            ->and($shopee->credentials)->toHaveKey('api_key')
            ->and($shopee->webhook_secret)->toStartWith('whsec_');
    });

    it('menyamakan company_id koneksi dengan cabangnya lewat state forBranch', function () {
        $branch = Branch::factory()->create();
        $connection = MarketplaceConnection::factory()->forBranch($branch)->create();

        expect($connection->branch_id)->toBe($branch->id)
            ->and($connection->company_id)->toBe($branch->company_id);
    });

    it('membuat pemetaan produk dengan state forConnection dan inactive', function () {
        $connection = MarketplaceConnection::factory()->create();
        $mapping = MarketplaceProductMapping::factory()->forConnection($connection)->create();
        $inactive = MarketplaceProductMapping::factory()->forConnection($connection)->inactive()->create();

        expect($mapping->marketplace_connection_id)->toBe($connection->id)
            ->and($mapping->product_id)->not->toBeNull()
            ->and($mapping->is_active)->toBeTrue()
            ->and($inactive->is_active)->toBeFalse();
    });

    it('membuat pemetaan pesanan dengan state forConnection, forSalesOrder, dan unsynced', function () {
        $connection = MarketplaceConnection::factory()->create();
        $salesOrder = SalesOrder::factory()->create();
        $mapping = MarketplaceOrderMapping::factory()
            ->forConnection($connection)
            ->forSalesOrder($salesOrder)
            ->unsynced()
            ->create();

        expect($mapping->marketplace_connection_id)->toBe($connection->id)
            ->and($mapping->sales_order_id)->toBe($salesOrder->id)
            ->and($mapping->synced_at)->toBeNull();
    });

    it('membuat log sinkronisasi dengan state arah dan status', function () {
        $connection = MarketplaceConnection::factory()->create();
        $inbound = MarketplaceSyncLog::factory()->forConnection($connection)->inbound()->pending()->create();
        $outbound = MarketplaceSyncLog::factory()->forConnection($connection)->outbound()->failed()->create();

        expect($inbound->marketplace_connection_id)->toBe($connection->id)
            ->and($inbound->direction)->toBe(MarketplaceSyncLog::DIRECTION_INBOUND)
            ->and($inbound->status)->toBe(MarketplaceSyncLog::STATUS_PENDING)
            ->and($outbound->direction)->toBe(MarketplaceSyncLog::DIRECTION_OUTBOUND)
            ->and($outbound->status)->toBe(MarketplaceSyncLog::STATUS_FAILED)
            ->and($outbound->message)->not->toBeEmpty();
    });
});

describe('Izin Marketplace', function () {
    it('mendaftarkan induk dan empat anak izin marketplace_connection', function () {
        expect(Permission::query()->whereIn('name', MARKETPLACE_PERMISSION_NAMES)->count())->toBe(5);

        $parent = Permission::query()->where('name', 'marketplace_connection')->firstOrFail();

        expect($parent->parent_id)->toBeNull()
            ->and($parent->display_name)->toBe('Marketplace Connection');

        foreach (['create', 'edit', 'delete', 'sync'] as $action) {
            $child = Permission::query()->where('name', "marketplace_connection.{$action}")->firstOrFail();

            expect($child->parent_id)->toBe($parent->id)
                ->and($child->display_name)->not->toBeEmpty();
        }
    });

    it('migrasi izin idempoten saat dijalankan ulang', function () {
        $migration = marketplaceMigration(MARKETPLACE_PERMISSION_MIGRATION);
        $firstCount = Permission::query()->whereIn('name', MARKETPLACE_PERMISSION_NAMES)->count();

        $migration->up();

        expect(Permission::query()->whereIn('name', MARKETPLACE_PERMISSION_NAMES)->count())
            ->toBe($firstCount)
            ->and($firstCount)->toBe(5);
    });

    it('down() migrasi izin menghapus seluruh izin marketplace lalu up() memulihkannya', function () {
        $migration = marketplaceMigration(MARKETPLACE_PERMISSION_MIGRATION);

        try {
            $migration->down();

            expect(Permission::query()->whereIn('name', MARKETPLACE_PERMISSION_NAMES)->count())->toBe(0);
        } finally {
            $migration->up();
        }

        expect(Permission::query()->whereIn('name', MARKETPLACE_PERMISSION_NAMES)->count())->toBe(5);
    });

    it('down() migrasi izin mempertahankan induk bila masih ada anak lain', function () {
        $migration = marketplaceMigration(MARKETPLACE_PERMISSION_MIGRATION);
        $migration->up();

        $parent = Permission::query()->where('name', 'marketplace_connection')->firstOrFail();
        Permission::query()->create([
            'name' => 'marketplace_connection.custom_extra',
            'display_name' => 'Custom Extra',
            'parent_id' => $parent->id,
        ]);

        try {
            $migration->down();

            expect(Permission::query()->where('name', 'marketplace_connection')->exists())->toBeTrue()
                ->and(Permission::query()->where('name', 'marketplace_connection.custom_extra')->exists())->toBeTrue()
                ->and(Permission::query()->where('name', 'marketplace_connection.create')->exists())->toBeFalse();
        } finally {
            Permission::query()->where('name', 'marketplace_connection.custom_extra')->delete();
            $migration->up();
        }
    });
});

describe('Rollback migrasi skema Marketplace', function () {
    it('down() menghapus tabel marketplace lalu up() memulihkannya', function () {
        $migration = marketplaceMigration(MARKETPLACE_SCHEMA_MIGRATION);

        try {
            $migration->down();

            foreach (MARKETPLACE_TABLES as $table) {
                expect(Schema::hasTable($table))->toBeFalse();
            }
        } finally {
            if (! Schema::hasTable('marketplace_connections')) {
                $migration->up();
            }
        }

        foreach (MARKETPLACE_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
        }
    });
});
