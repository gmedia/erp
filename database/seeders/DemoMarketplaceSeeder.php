<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Models\SalesOrder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo Marketplace (T6C-MKT-PR4, #1463).
 *
 * - Idempoten: koneksi dikunci pada (perusahaan, provider, nama), pemetaan produk pada
 *   (koneksi, external_product_id), pemetaan pesanan pada (koneksi, external_order_id), dan
 *   log sinkronisasi pada kombinasi koneksi + arah + entitas + status + waktu. Menjalankan
 *   ulang seeder tidak menambah baris.
 * - Perusahaan dan cabang diturunkan dari karyawan jangkar (`EMP-000001`), bukan di-hardcode.
 *   Tidak ada nama brand, domain, atau tenant (Rule 0).
 * - Kredensial dan webhook secret hanya berisi nilai placeholder yang disimpan terenkripsi
 *   oleh cast model, bukan kredensial penyedia nyata.
 * - Nilai operasional realistis: nama toko, ID produk/SKU eksternal, nomor pesanan, dan pesan
 *   log berbahasa Indonesia; seluruh status (pending, success, failed) dan arah (inbound,
 *   outbound) terwakili.
 *
 * Dijalankan SETELAH master, produk, pelanggan, dan pesanan demo tersedia (lihat DatabaseSeeder).
 */
class DemoMarketplaceSeeder extends Seeder
{
    /** Karyawan acuan untuk menemukan perusahaan demo aktif. */
    private const COMPANY_ANCHOR_CODE = 'EMP-000001';

    /**
     * Definisi koneksi demo per penyedia.
     *
     * @var list<array{
     *     provider: string,
     *     name: string,
     *     credentials: array<string, string>,
     *     webhook_secret: string,
     *     config: array<string, bool>,
     *     is_active: bool,
     *     last_synced_at: string
     * }>
     */
    private const CONNECTIONS = [
        [
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko Resmi Nusantara',
            'credentials' => [
                'partner_id' => '100234567',
                'partner_key' => 'ubah-partner-key-shopee-2027',
                'shop_id' => '778899',
            ],
            'webhook_secret' => 'whsec_9f2c7a41e8b64d03a5c1',
            'config' => [
                'sync_stock' => true,
                'sync_price' => true,
                'sync_orders' => true,
            ],
            'is_active' => true,
            'last_synced_at' => '2026-12-04 13:07:00',
        ],
        [
            'provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA,
            'name' => 'Toko Resmi Andalan',
            'credentials' => [
                'client_id' => '9f2c7a41e8b64d03',
                'client_secret' => 'ubah-client-secret-tokopedia-2027',
            ],
            'webhook_secret' => 'whsec_4b8d1e6f2a9c7d05e3f2',
            'config' => [
                'sync_stock' => true,
                'sync_price' => true,
                'sync_orders' => true,
            ],
            'is_active' => true,
            'last_synced_at' => '2026-12-05 15:10:00',
        ],
    ];

    /**
     * Pemetaan produk per provider; produk diambil dari katalog demo yang sudah ada.
     *
     * @var array<string, list<array{code: string, external_product_id: string, external_sku: string, is_active: bool}>>
     */
    private const PRODUCT_MAPPINGS = [
        MarketplaceConnection::PROVIDER_SHOPEE => [
            ['code' => 'FG-FURN-001', 'external_product_id' => 'SHP-100001', 'external_sku' => 'MEJA-EKS-001', 'is_active' => true],
            ['code' => 'EL-PER-001', 'external_product_id' => 'SHP-100002', 'external_sku' => 'MOUSE-WRL-170', 'is_active' => true],
            ['code' => 'EL-PER-002', 'external_product_id' => 'SHP-100003', 'external_sku' => 'KABEL-HDMI-2M', 'is_active' => true],
            ['code' => 'FG-FURN-002', 'external_product_id' => 'SHP-100004', 'external_sku' => 'KURSI-ERG-002', 'is_active' => false],
        ],
        MarketplaceConnection::PROVIDER_TOKOPEDIA => [
            ['code' => 'FG-FURN-001', 'external_product_id' => 'TKP-200001', 'external_sku' => 'MEJA-EKS-001', 'is_active' => true],
            ['code' => 'FG-FURN-002', 'external_product_id' => 'TKP-200002', 'external_sku' => 'KURSI-ERG-002', 'is_active' => true],
            ['code' => 'EL-PER-001', 'external_product_id' => 'TKP-200003', 'external_sku' => 'MOUSE-WRL-170', 'is_active' => true],
        ],
    ];

    /**
     * Pemetaan pesanan per provider. `order_index` menunjuk pesanan ERP demo yang sudah ada;
     * null berarti pesanan eksternal belum tertaut ke sales order (mis. masih diproses).
     *
     * @var array<string, list<array{
     *     external_order_id: string,
     *     external_status: string,
     *     order_index: int|null,
     *     ordered_at: string,
     *     synced_at: string|null
     * }>>
     */
    private const ORDER_MAPPINGS = [
        MarketplaceConnection::PROVIDER_SHOPEE => [
            [
                'external_order_id' => 'SHP-261202-0001',
                'external_status' => 'paid',
                'order_index' => 0,
                'ordered_at' => '2026-12-02 10:15:00',
                'synced_at' => '2026-12-02 10:16:00',
            ],
            [
                'external_order_id' => 'SHP-261203-0002',
                'external_status' => 'shipped',
                'order_index' => 1,
                'ordered_at' => '2026-12-03 09:40:00',
                'synced_at' => '2026-12-03 09:42:00',
            ],
            [
                'external_order_id' => 'SHP-261204-0003',
                'external_status' => 'delivered',
                'order_index' => 2,
                'ordered_at' => '2026-12-04 13:05:00',
                'synced_at' => '2026-12-04 13:07:00',
            ],
        ],
        MarketplaceConnection::PROVIDER_TOKOPEDIA => [
            [
                'external_order_id' => 'TKP-261204-0001',
                'external_status' => 'paid',
                'order_index' => 3,
                'ordered_at' => '2026-12-04 15:20:00',
                'synced_at' => '2026-12-04 15:22:00',
            ],
            [
                'external_order_id' => 'TKP-261205-0002',
                'external_status' => 'processing',
                'order_index' => null,
                'ordered_at' => '2026-12-05 11:05:00',
                'synced_at' => null,
            ],
        ],
    ];

    /**
     * Log sinkronisasi per provider. Entitas dapat menunjuk pemetaan produk (`product_code`)
     * atau pemetaan pesanan (`external_order_id`).
     *
     * @var array<string, list<array{
     *     direction: string,
     *     entity_type: string,
     *     product_code: string|null,
     *     external_order_id: string|null,
     *     status: string,
     *     message: string|null,
     *     payload: array<string, mixed>,
     *     created_at: string
     * }>>
     */
    private const SYNC_LOGS = [
        MarketplaceConnection::PROVIDER_SHOPEE => [
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'stock',
                'product_code' => 'EL-PER-001',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['external_product_id' => 'SHP-100002', 'external_sku' => 'MOUSE-WRL-170', 'stock' => 42],
                'created_at' => '2026-12-02 09:00:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'price',
                'product_code' => 'EL-PER-001',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['external_product_id' => 'SHP-100002', 'external_sku' => 'MOUSE-WRL-170', 'price' => 165000],
                'created_at' => '2026-12-02 09:01:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_INBOUND,
                'entity_type' => 'order',
                'product_code' => null,
                'external_order_id' => 'SHP-261202-0001',
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['source' => 'webhook', 'external_order_id' => 'SHP-261202-0001', 'duplicate' => false, 'unmapped_items' => []],
                'created_at' => '2026-12-02 10:16:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'stock',
                'product_code' => 'EL-PER-002',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_FAILED,
                'message' => 'Marketplace menolak pembaruan stok karena SKU sedang nonaktif.',
                'payload' => ['external_product_id' => 'SHP-100003', 'external_sku' => 'KABEL-HDMI-2M', 'stock' => 18],
                'created_at' => '2026-12-03 11:20:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'price',
                'product_code' => 'FG-FURN-001',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['external_product_id' => 'SHP-100001', 'external_sku' => 'MEJA-EKS-001', 'price' => 1500000],
                'created_at' => '2026-12-03 11:21:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_INBOUND,
                'entity_type' => 'order',
                'product_code' => null,
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_PENDING,
                'message' => 'Pesanan menunggu antrean impor.',
                'payload' => ['source' => 'pull', 'external_order_id' => 'SHP-261204-0003'],
                'created_at' => '2026-12-04 08:00:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'stock',
                'product_code' => 'FG-FURN-001',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['external_product_id' => 'SHP-100001', 'external_sku' => 'MEJA-EKS-001', 'stock' => 12],
                'created_at' => '2026-12-04 13:07:00',
            ],
        ],
        MarketplaceConnection::PROVIDER_TOKOPEDIA => [
            [
                'direction' => MarketplaceSyncLog::DIRECTION_INBOUND,
                'entity_type' => 'order',
                'product_code' => null,
                'external_order_id' => 'TKP-261204-0001',
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['source' => 'webhook', 'external_order_id' => 'TKP-261204-0001', 'duplicate' => false, 'unmapped_items' => []],
                'created_at' => '2026-12-04 15:22:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'stock',
                'product_code' => 'FG-FURN-002',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_SUCCESS,
                'message' => null,
                'payload' => ['external_product_id' => 'TKP-200002', 'external_sku' => 'KURSI-ERG-002', 'stock' => 24],
                'created_at' => '2026-12-05 10:00:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'price',
                'product_code' => 'FG-FURN-002',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_FAILED,
                'message' => 'Marketplace menolak pembaruan harga: selisih harga minimum 5%.',
                'payload' => ['external_product_id' => 'TKP-200002', 'external_sku' => 'KURSI-ERG-002', 'price' => 750000],
                'created_at' => '2026-12-05 10:05:00',
            ],
            [
                'direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND,
                'entity_type' => 'stock',
                'product_code' => 'EL-PER-001',
                'external_order_id' => null,
                'status' => MarketplaceSyncLog::STATUS_PENDING,
                'message' => 'Pembaruan stok menunggu jadwal sinkronisasi berikutnya.',
                'payload' => ['external_product_id' => 'TKP-200003', 'external_sku' => 'MOUSE-WRL-170', 'stock' => 42],
                'created_at' => '2026-12-05 15:10:00',
            ],
        ],
    ];

    public function run(): void
    {
        $company = $this->resolveCompany();

        if ($company === null) {
            return;
        }

        $branch = Branch::query()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->first();

        if ($branch === null) {
            return;
        }

        $products = $this->resolveProducts($company);
        $orders = $this->resolveOrders($company, $branch);

        foreach (self::CONNECTIONS as $definition) {
            $provider = $definition['provider'];
            $connection = $this->seedConnection($company, $branch, $definition);
            $productMappings = $this->seedProductMappings($connection, $provider, $products);
            $orderMappings = $this->seedOrderMappings($connection, $provider, $orders);

            $this->seedSyncLogs($connection, $provider, $productMappings, $orderMappings);
        }
    }

    private function resolveCompany(): ?Company
    {
        $employee = Employee::query()
            ->where('employee_id', self::COMPANY_ANCHOR_CODE)
            ->with('currentEmployment')
            ->first();

        return $employee?->currentEmployment?->company_id
            ? Company::query()->find($employee->currentEmployment->company_id)
            : Company::query()->orderBy('id')->first();
    }

    /**
     * @return Collection<string, Product>
     */
    private function resolveProducts(Company $company): Collection
    {
        $codes = [];

        foreach (self::PRODUCT_MAPPINGS as $mappings) {
            foreach ($mappings as $mapping) {
                $codes[] = $mapping['code'];
            }
        }

        return Product::query()
            ->whereIn('code', array_values(array_unique($codes)))
            ->where(fn ($query) => $query
                ->where('company_id', $company->id)
                ->orWhereNull('company_id'))
            ->get()
            ->keyBy('code');
    }

    /**
     * @return Collection<int, SalesOrder>
     */
    private function resolveOrders(Company $company, Branch $branch): Collection
    {
        $orders = SalesOrder::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->values();

        if ($orders->isNotEmpty()) {
            return $orders;
        }

        return SalesOrder::query()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->limit(5)
            ->get()
            ->values();
    }

    /**
     * @param  array{
     *     provider: string,
     *     name: string,
     *     credentials: array<string, string>,
     *     webhook_secret: string,
     *     config: array<string, bool>,
     *     is_active: bool,
     *     last_synced_at: string
     * }  $definition
     */
    private function seedConnection(Company $company, Branch $branch, array $definition): MarketplaceConnection
    {
        return MarketplaceConnection::query()->updateOrCreate(
            [
                'company_id' => $company->id,
                'provider' => $definition['provider'],
                'name' => $definition['name'],
            ],
            [
                'branch_id' => $branch->id,
                'credentials' => $definition['credentials'],
                'webhook_secret' => $definition['webhook_secret'],
                'config' => $definition['config'],
                'is_active' => $definition['is_active'],
                'last_synced_at' => Carbon::parse($definition['last_synced_at']),
            ],
        );
    }

    /**
     * @param  Collection<string, Product>  $products
     * @return array<string, MarketplaceProductMapping>
     */
    private function seedProductMappings(
        MarketplaceConnection $connection,
        string $provider,
        Collection $products,
    ): array {
        $mappings = [];

        foreach (self::PRODUCT_MAPPINGS[$provider] ?? [] as $definition) {
            $product = $products->get($definition['code']);

            if (! $product instanceof Product) {
                continue;
            }

            $mapping = MarketplaceProductMapping::query()->updateOrCreate(
                [
                    'marketplace_connection_id' => $connection->id,
                    'external_product_id' => $definition['external_product_id'],
                ],
                [
                    'product_id' => $product->id,
                    'external_sku' => $definition['external_sku'],
                    'is_active' => $definition['is_active'],
                ],
            );

            $mappings[$definition['code']] = $mapping;
        }

        return $mappings;
    }

    /**
     * @param  Collection<int, SalesOrder>  $orders
     * @return array<string, MarketplaceOrderMapping>
     */
    private function seedOrderMappings(
        MarketplaceConnection $connection,
        string $provider,
        Collection $orders,
    ): array {
        $mappings = [];

        foreach (self::ORDER_MAPPINGS[$provider] ?? [] as $definition) {
            $salesOrder = $definition['order_index'] !== null
                ? $orders->get($definition['order_index'])
                : null;
            $syncedAt = $definition['synced_at'] !== null
                ? Carbon::parse($definition['synced_at'])
                : null;

            $mapping = MarketplaceOrderMapping::query()->updateOrCreate(
                [
                    'marketplace_connection_id' => $connection->id,
                    'external_order_id' => $definition['external_order_id'],
                ],
                [
                    'sales_order_id' => $salesOrder?->id,
                    'external_status' => $definition['external_status'],
                    'metadata' => [
                        'source' => 'webhook',
                        'external_status' => $definition['external_status'],
                        'ordered_at' => Carbon::parse($definition['ordered_at'])->toDateTimeString(),
                        'currency' => 'IDR',
                        'external_customer_id' => 'CUST-' . $definition['external_order_id'],
                        'unmapped_items' => [],
                        'external' => [
                            'order_id' => $definition['external_order_id'],
                            'sales_order_number' => $salesOrder?->order_number,
                        ],
                    ],
                    'synced_at' => $syncedAt,
                ],
            );

            $mappings[$definition['external_order_id']] = $mapping;
        }

        return $mappings;
    }

    /**
     * @param  array<string, MarketplaceProductMapping>  $productMappings
     * @param  array<string, MarketplaceOrderMapping>  $orderMappings
     */
    private function seedSyncLogs(
        MarketplaceConnection $connection,
        string $provider,
        array $productMappings,
        array $orderMappings,
    ): void {
        foreach (self::SYNC_LOGS[$provider] ?? [] as $definition) {
            $entityId = null;

            if ($definition['product_code'] !== null) {
                $mapping = $productMappings[$definition['product_code']] ?? null;

                if ($mapping === null) {
                    continue;
                }

                $entityId = $mapping->id;
            } elseif ($definition['external_order_id'] !== null) {
                $mapping = $orderMappings[$definition['external_order_id']] ?? null;

                if ($mapping === null) {
                    continue;
                }

                $entityId = $mapping->id;
            }

            $createdAt = Carbon::parse($definition['created_at']);
            $payload = $definition['payload'];

            if ($definition['product_code'] !== null) {
                $mapping = $productMappings[$definition['product_code']] ?? null;
                $payload = array_merge([
                    'mapping_id' => $entityId,
                    'product_id' => $mapping?->product_id,
                ], $payload);
            }

            if ($definition['external_order_id'] !== null) {
                $mapping = $orderMappings[$definition['external_order_id']] ?? null;
                $payload = array_merge([
                    'sales_order_id' => $mapping?->sales_order_id,
                ], $payload);
            }

            MarketplaceSyncLog::query()->updateOrCreate(
                [
                    'marketplace_connection_id' => $connection->id,
                    'direction' => $definition['direction'],
                    'entity_type' => $definition['entity_type'],
                    'entity_id' => $entityId,
                    'status' => $definition['status'],
                    'created_at' => $createdAt,
                ],
                [
                    'message' => $definition['message'],
                    'payload' => $payload,
                ],
            );
        }
    }
}
