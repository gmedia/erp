<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Actions\SalesOrders\GenerateSalesOrderNumberAction;
use App\Actions\SalesOrders\StoreSalesOrderAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\Marketplace\Concerns\ResolvesMarketplaceAdapter;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sinkronisasi pesanan marketplace masuk (T6C-MKT-PR2, #1461).
 *
 * Bentuk pesanan kanonis yang dihasilkan adapter `parseOrderWebhook()` / `fetchOrders()`
 * (bentuk asli penyedia dinormalisasi di adapter, tidak diasumsikan di layanan ini):
 * [
 *   'external_order_id' => 'string wajib (1-255 karakter)',
 *   'external_status' => 'string opsional (mis. paid, shipped)',
 *   'ordered_at' => 'string tanggal ISO opsional (default: sekarang)',
 *   'currency' => 'string opsional (SO lokal selalu IDR)',
 *   'notes' => 'string opsional',
 *   'metadata' => ['array opsional milik penyedia'],
 *   'customer' => [
 *     'external_customer_id' => 'string opsional',
 *     'name' => 'string opsional',
 *     'email' => 'string opsional',
 *     'phone' => 'string opsional',
 *     'address' => 'string opsional',
 *   ],
 *   'items' => [[
 *     'external_product_id' => 'string opsional',
 *     'external_sku' => 'string opsional',
 *     'description' => 'string opsional',
 *     'quantity' => 'numeric > 0',
 *     'unit_price' => 'numeric >= 0 opsional (fallback harga produk)',
 *   ]],
 * ]
 *
 * Idempotensi: unik per `(marketplace_connection_id, external_order_id)`. Pesanan yang sudah
 * dipetakan ke SalesOrder tidak membuat SalesOrder kedua. Item tanpa pemetaan produk tidak
 * menggagalkan impor; item tersebut dilewati dan dicatat di `unmapped_items` pada metadata
 * pemetaan serta payload log sinkronisasi. Bila tidak ada item yang terpetakan, pemetaan tetap
 * dibuat dengan `sales_order_id = null` dan log berstatus `failed`.
 */
class MarketplaceOrderSyncService
{
    use ResolvesMarketplaceAdapter;

    public const SOURCE_WEBHOOK = 'webhook';

    public const SOURCE_PULL = 'pull';

    public const SOURCE_MANUAL = 'manual';

    public function __construct(
        private readonly StoreSalesOrderAction $storeOrder,
        private readonly GenerateSalesOrderNumberAction $numbers,
        private readonly MarketplaceSyncLogger $logger,
        private readonly ?MarketplaceAdapterManager $adapters = null,
    ) {}

    /**
     * Parse payload webhook mentah memakai adapter koneksi lalu ingest semua pesanan.
     *
     * @param  array<string, mixed>  $payload
     * @return list<MarketplaceOrderMapping>
     */
    public function ingestWebhookPayload(MarketplaceConnection $connection, array $payload): array
    {
        $adapter = $this->resolveAdapter($connection, $this->adapters);

        try {
            $orders = $adapter->parseOrderWebhook($payload);
        } catch (Throwable $exception) {
            $this->logger->log(
                $connection,
                MarketplaceSyncLog::DIRECTION_INBOUND,
                'order',
                null,
                MarketplaceSyncLog::STATUS_FAILED,
                Str::limit('Failed to parse marketplace webhook: ' . $exception->getMessage(), 1000, ''),
                ['source' => self::SOURCE_WEBHOOK],
            );

            throw new MarketplaceSyncException(
                'Failed to parse marketplace order webhook: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        return $this->ingestMany($connection, $orders, self::SOURCE_WEBHOOK);
    }

    /**
     * @param  iterable<mixed>  $orders
     * @return list<MarketplaceOrderMapping>
     */
    public function ingestMany(
        MarketplaceConnection $connection,
        iterable $orders,
        string $source = self::SOURCE_WEBHOOK,
    ): array {
        $mappings = [];

        foreach ($orders as $order) {
            if (! is_array($order)) {
                $this->logger->log(
                    $connection,
                    MarketplaceSyncLog::DIRECTION_INBOUND,
                    'order',
                    null,
                    MarketplaceSyncLog::STATUS_FAILED,
                    'Marketplace order payload must be an array.',
                    ['source' => $source],
                );

                continue;
            }

            try {
                $mappings[] = $this->ingest($connection, $order, $source);
            } catch (MarketplaceSyncException) {
                // ingest() sudah mencatat kegagalan; lanjutkan pesanan lain dalam batch.
            }
        }

        return $mappings;
    }

    /**
     * @param  array<string, mixed>  $order
     *
     * @throws MarketplaceSyncException
     */
    public function ingest(
        MarketplaceConnection $connection,
        array $order,
        string $source = self::SOURCE_WEBHOOK,
    ): MarketplaceOrderMapping {
        $this->assertConnectionActive($connection);

        try {
            $normalized = $this->normalizeOrder($order);
        } catch (MarketplaceSyncException $exception) {
            $this->logger->log(
                $connection,
                MarketplaceSyncLog::DIRECTION_INBOUND,
                'order',
                null,
                MarketplaceSyncLog::STATUS_FAILED,
                Str::limit($exception->getMessage(), 1000, ''),
                [
                    'source' => $source,
                    'external_order_id' => is_string($order['external_order_id'] ?? null)
                        ? $order['external_order_id']
                        : null,
                ],
            );

            throw $exception;
        }

        try {
            /** @var array{mapping: MarketplaceOrderMapping, status: string, message: string|null, duplicate: bool, unmapped_items: list<array<string, mixed>>} $outcome */
            $outcome = TransactionRetrier::run(
                fn (): array => $this->syncWithinTransaction($connection, $normalized, $source),
                'concurrency.conflict',
            );
        } catch (Throwable $exception) {
            $this->logger->log(
                $connection,
                MarketplaceSyncLog::DIRECTION_INBOUND,
                'order',
                null,
                MarketplaceSyncLog::STATUS_FAILED,
                Str::limit($exception->getMessage(), 1000, ''),
                [
                    'source' => $source,
                    'external_order_id' => $normalized['external_order_id'],
                ],
            );

            if ($exception instanceof MarketplaceSyncException) {
                throw $exception;
            }

            throw new MarketplaceSyncException(
                "Failed to import marketplace order [{$normalized['external_order_id']}]: {$exception->getMessage()}",
                0,
                $exception,
            );
        }

        $mapping = $outcome['mapping'];

        $this->logger->log(
            $connection,
            MarketplaceSyncLog::DIRECTION_INBOUND,
            'order',
            $mapping->id,
            $outcome['status'],
            $outcome['message'],
            [
                'source' => $source,
                'external_order_id' => $mapping->external_order_id,
                'sales_order_id' => $mapping->sales_order_id,
                'duplicate' => $outcome['duplicate'],
                'unmapped_items' => $outcome['unmapped_items'],
            ],
        );

        return $mapping;
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{mapping: MarketplaceOrderMapping, status: string, message: string|null, duplicate: bool, unmapped_items: list<array<string, mixed>>}
     */
    private function syncWithinTransaction(
        MarketplaceConnection $connection,
        array $normalized,
        string $source,
    ): array {
        /** @var MarketplaceConnection|null $locked */
        $locked = MarketplaceConnection::query()->whereKey($connection->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw new MarketplaceSyncException('Marketplace connection not found.');
        }

        if (! $locked->is_active) {
            throw MarketplaceSyncException::connectionInactive($locked);
        }

        $companyId = $this->resolveCompanyId($locked);
        $branchId = $this->resolveBranchId($locked, $companyId);
        $externalOrderId = (string) $normalized['external_order_id'];

        $existing = MarketplaceOrderMapping::query()
            ->where('marketplace_connection_id', $locked->getKey())
            ->where('external_order_id', $externalOrderId)
            ->lockForUpdate()
            ->first();

        /** @var list<array<string, mixed>> $items */
        $items = $normalized['items'];
        [$mappedItems, $unmappedItems] = $this->mapItems($locked, $companyId, $items);

        $duplicate = $existing !== null && $existing->sales_order_id !== null;
        $metadata = array_merge($existing->metadata ?? [], [
            'source' => $source,
            'external_status' => $normalized['external_status'] ?? $existing?->external_status,
            'ordered_at' => $normalized['ordered_at']->toDateTimeString(),
            'currency' => $normalized['currency'],
            'external_customer_id' => $normalized['customer']['external_customer_id'] ?? null,
            'unmapped_items' => $unmappedItems,
            'external' => $normalized['metadata'],
        ]);

        $salesOrder = null;

        if ($mappedItems !== [] && ($existing === null || $existing->sales_order_id === null)) {
            $customer = $this->resolveOrCreateCustomer($locked, $normalized['customer'], $branchId);

            $salesOrder = $this->storeOrder->execute(
                [
                    'order_number' => $this->resolveOrderNumber(
                        $branchId,
                        $companyId,
                        $normalized['ordered_at'],
                    ),
                    'customer_id' => $customer->id,
                    'branch_id' => $branchId,
                    'company_id' => $companyId,
                    'order_date' => $normalized['ordered_at']->toDateString(),
                    'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
                    'currency' => 'IDR',
                    'notes' => $this->buildNotes($locked, $normalized),
                ],
                $mappedItems,
                [],
                null,
            );
        }

        $mapping = $existing ?? new MarketplaceOrderMapping([
            'marketplace_connection_id' => $locked->getKey(),
            'external_order_id' => $externalOrderId,
        ]);

        $mapping->fill([
            'external_status' => $normalized['external_status'] ?? $existing?->external_status,
            'metadata' => $metadata,
            'synced_at' => now(),
        ]);

        if ($salesOrder !== null) {
            $mapping->sales_order_id = $salesOrder->id;
        }

        $mapping->save();
        $locked->forceFill(['last_synced_at' => now()])->save();

        if ($duplicate) {
            $status = MarketplaceSyncLog::STATUS_SUCCESS;
            $message = 'Marketplace order already imported.';
        } elseif ($mappedItems === []) {
            $status = MarketplaceSyncLog::STATUS_FAILED;
            $message = "No mapped products for marketplace order [{$externalOrderId}].";
        } else {
            $status = MarketplaceSyncLog::STATUS_SUCCESS;
            $message = $unmappedItems !== []
                ? count($unmappedItems) . ' unmapped marketplace item(s) skipped.'
                : null;
        }

        return [
            'mapping' => $mapping->refresh(),
            'status' => $status,
            'message' => $message,
            'duplicate' => $duplicate,
            'unmapped_items' => $unmappedItems,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function mapItems(MarketplaceConnection $connection, ?int $companyId, array $items): array
    {
        if ($items === []) {
            return [[], []];
        }

        $externalProductIds = [];
        $externalSkus = [];

        foreach ($items as $item) {
            $externalProductId = $this->stringValue($item['external_product_id'] ?? null);
            $externalSku = $this->stringValue($item['external_sku'] ?? null);

            if ($externalProductId !== null) {
                $externalProductIds[] = $externalProductId;
            }

            if ($externalSku !== null) {
                $externalSkus[] = $externalSku;
            }
        }

        $mappings = [];

        if ($externalProductIds !== [] || $externalSkus !== []) {
            $mappings = MarketplaceProductMapping::query()
                ->where('marketplace_connection_id', $connection->getKey())
                ->where('is_active', true)
                ->with('product')
                ->where(function ($query) use ($externalProductIds, $externalSkus): void {
                    if ($externalProductIds !== []) {
                        $query->whereIn('external_product_id', $externalProductIds);
                    }

                    if ($externalSkus !== []) {
                        if ($externalProductIds !== []) {
                            $query->orWhereIn('external_sku', $externalSkus);
                        } else {
                            $query->whereIn('external_sku', $externalSkus);
                        }
                    }
                })
                ->get()
                ->all();
        }

        $byProductId = [];
        $bySku = [];

        foreach ($mappings as $mapping) {
            $byProductId[strtolower($mapping->external_product_id)] = $mapping;

            if ($mapping->external_sku !== null && trim($mapping->external_sku) !== '') {
                $bySku[strtolower(trim($mapping->external_sku))] = $mapping;
            }
        }

        $mappedItems = [];
        $unmappedItems = [];
        $companies = app(CompanyScopeResolver::class);

        foreach ($items as $index => $item) {
            $externalProductId = $this->stringValue($item['external_product_id'] ?? null);
            $externalSku = $this->stringValue($item['external_sku'] ?? null);

            $mapping = null;

            if ($externalProductId !== null && isset($byProductId[strtolower($externalProductId)])) {
                $mapping = $byProductId[strtolower($externalProductId)];
            } elseif ($externalSku !== null && isset($bySku[strtolower($externalSku)])) {
                $mapping = $bySku[strtolower($externalSku)];
            }

            $description = $this->stringValue($item['description'] ?? null);
            $flag = [
                'external_product_id' => $externalProductId,
                'external_sku' => $externalSku,
                'description' => $description,
            ];

            if ($mapping === null) {
                $unmappedItems[] = [...$flag, 'reason' => 'unmapped'];

                continue;
            }

            $product = $mapping->product;
            $productCompanyId = $companies->normalizeCompanyId(
                $product->company_id !== null ? (int) $product->company_id : null,
            );

            if ($companyId !== null && $productCompanyId !== null && $productCompanyId !== $companyId) {
                $unmappedItems[] = [...$flag, 'reason' => 'product_company_mismatch'];

                continue;
            }

            $quantity = $this->decimalValue($item['quantity'] ?? null);

            if ($quantity === null || bccomp($quantity, '0', 2) <= 0) {
                $unmappedItems[] = [...$flag, 'reason' => 'invalid_quantity'];

                continue;
            }

            $hasExplicitPrice = array_key_exists('unit_price', $item)
                && $item['unit_price'] !== null
                && $item['unit_price'] !== '';
            $unitPrice = $hasExplicitPrice ? $this->decimalValue($item['unit_price']) : null;

            if ($unitPrice === null) {
                $hasExplicitPrice = false;
                $unitPrice = $this->decimalValue($product->selling_price) ?? '0.00';
            }

            if (bccomp($unitPrice, '0', 2) < 0) {
                $unitPrice = '0.00';
            }

            $mappedItems[] = [
                'item_type' => $product->type === 'service'
                    ? SalesOrderItem::ITEM_TYPE_SERVICE
                    : SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'product_id' => $product->id,
                'unit_id' => $product->unit_id,
                'description' => mb_substr($description ?? $product->name, 0, 500),
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'price_source' => $hasExplicitPrice
                    ? SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE
                    : SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT,
                'discount_percent' => 0,
                'sort_order' => $index,
            ];
        }

        return [$mappedItems, $unmappedItems];
    }

    /**
     * @param  array<string, mixed>  $customerData
     */
    private function resolveOrCreateCustomer(
        MarketplaceConnection $connection,
        array $customerData,
        int $branchId,
    ): Customer {
        $name = $this->stringValue($customerData['name'] ?? null);
        $name = $name !== null ? mb_substr($name, 0, 255) : 'Marketplace Customer';
        $email = $this->stringValue($customerData['email'] ?? null);
        $email = $email !== null ? strtolower($email) : null;
        $phoneRaw = $this->stringValue($customerData['phone'] ?? null);
        $phone = $phoneRaw !== null ? mb_substr($phoneRaw, 0, 20) : null;
        $address = $this->stringValue($customerData['address'] ?? null) ?? '-';
        $externalCustomerId = $this->stringValue($customerData['external_customer_id'] ?? null);

        if ($email !== null) {
            $existing = Customer::query()
                ->where('branch_id', $branchId)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();

            if ($existing instanceof Customer) {
                return $existing;
            }
        } elseif ($phone !== null && $phone !== '') {
            $existing = Customer::query()
                ->where('branch_id', $branchId)
                ->where('phone', $phone)
                ->first();

            if ($existing instanceof Customer) {
                return $existing;
            }
        }

        // Pelanggan tanpa email, atau yang emailnya sudah dipakai cabang lain, tersimpan dengan email sintetis
        // deterministik. Dicari lebih dulu supaya pesanan berikutnya tidak membuat pelanggan kedua.
        $syntheticEmail = $this->syntheticCustomerEmail($connection, $email === null
            ? ($externalCustomerId ?? ($phone !== null && $phone !== '' ? $phone : $name)) . '|' . $branchId
            : 'email|' . $email . '|' . $branchId);
        $existing = Customer::query()
            ->where('branch_id', $branchId)
            ->whereRaw('LOWER(email) = ?', [$syntheticEmail])
            ->first();

        if ($existing instanceof Customer) {
            return $existing;
        }

        $companyId = Customer::resolveCompanyIdFor(new Customer(['branch_id' => $branchId]));
        $sameEmail = Customer::query()->whereRaw('LOWER(email) = ?', [$email]);
        CompanyQueryScope::apply($sameEmail, $companyId);
        $customerEmail = $email === null || $sameEmail->exists() ? $syntheticEmail : $email;

        $categoryId = CustomerCategory::query()->orderBy('id')->value('id');

        if ($categoryId === null) {
            $categoryId = CustomerCategory::query()->create(['name' => 'Marketplace'])->id;
        }

        return Customer::query()->create([
            'company_id' => $companyId,
            'name' => $name,
            'email' => $customerEmail,
            'phone' => $phone !== null && $phone !== '' ? $phone : null,
            'address' => $address,
            'branch_id' => $branchId,
            'category_id' => (int) $categoryId,
            'status' => 'active',
            'notes' => 'Marketplace ' . $connection->provider . ' customer'
                . ($externalCustomerId !== null ? ' ' . $externalCustomerId : ''),
        ]);
    }

    private function syntheticCustomerEmail(MarketplaceConnection $connection, string $seed): string
    {
        return 'marketplace-' . $connection->ulid . '-' . substr(hash('sha256', $seed), 0, 12)
            . '@marketplace.invalid';
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function buildNotes(MarketplaceConnection $connection, array $normalized): string
    {
        $parts = ["Marketplace {$connection->provider} order {$normalized['external_order_id']}"];

        if ($normalized['external_status'] !== null) {
            $parts[] = "External status: {$normalized['external_status']}";
        }

        if ($normalized['notes'] !== null) {
            $parts[] = (string) $normalized['notes'];
        }

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array{
     *     external_order_id: string,
     *     external_status: string|null,
     *     ordered_at: Carbon,
     *     currency: string,
     *     notes: string|null,
     *     metadata: array<string, mixed>,
     *     customer: array<string, mixed>,
     *     items: list<array<string, mixed>>
     * }
     */
    private function normalizeOrder(array $order): array
    {
        $externalOrderId = $this->stringValue($order['external_order_id'] ?? null);

        if ($externalOrderId === null || mb_strlen($externalOrderId) > 255) {
            throw MarketplaceSyncException::invalidOrder(
                'Marketplace order requires a valid external_order_id (1-255 chars).',
            );
        }

        $externalStatusRaw = $this->stringValue($order['external_status'] ?? null);
        $externalStatus = $externalStatusRaw !== null ? mb_substr($externalStatusRaw, 0, 64) : null;

        $orderedAt = Carbon::now();
        $rawDate = $order['ordered_at'] ?? null;

        if ($rawDate instanceof DateTimeInterface) {
            $orderedAt = Carbon::instance($rawDate);
        } elseif (is_string($rawDate) && trim($rawDate) !== '') {
            try {
                $orderedAt = Carbon::parse($rawDate);
            } catch (Throwable) {
                $orderedAt = Carbon::now();
            }
        }

        $customer = $order['customer'] ?? null;

        if (! is_array($customer)) {
            $customer = array_filter([
                'external_customer_id' => $order['external_customer_id'] ?? $order['customer_id'] ?? null,
                'name' => $order['customer_name'] ?? null,
                'email' => $order['customer_email'] ?? null,
                'phone' => $order['customer_phone'] ?? null,
                'address' => $order['customer_address'] ?? null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');
        }

        $items = [];

        if (is_array($order['items'] ?? null)) {
            foreach ($order['items'] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
        }

        $metadata = is_array($order['metadata'] ?? null) ? $order['metadata'] : [];
        $currency = $this->stringValue($order['currency'] ?? null);
        $currency = $currency !== null ? strtoupper(mb_substr($currency, 0, 3)) : 'IDR';

        return [
            'external_order_id' => $externalOrderId,
            'external_status' => $externalStatus,
            'ordered_at' => $orderedAt,
            'currency' => $currency,
            'notes' => $this->stringValue($order['notes'] ?? null),
            'metadata' => $metadata,
            'customer' => array_intersect_key(
                $customer,
                array_flip(['external_customer_id', 'name', 'email', 'phone', 'address']),
            ),
            'items' => $items,
        ];
    }

    private function resolveOrderNumber(int $branchId, ?int $companyId, Carbon $date): string
    {
        // `sales_orders.order_number` unik global, sedangkan counter per perusahaan dapat mulai dari 1.
        // Ambil nomor urut berikutnya sampai tidak bentrok dengan perusahaan lain (format tetap standar).
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $number = $this->numbers->execute($branchId, $date, $companyId);

            if (! SalesOrder::query()->where('order_number', $number)->exists()) {
                return $number;
            }
        }

        throw new MarketplaceSyncException('Unable to allocate a unique sales order number for marketplace order.');
    }

    private function resolveCompanyId(MarketplaceConnection $connection): ?int
    {
        if ($connection->company_id !== null) {
            return (int) $connection->company_id;
        }

        if ($connection->branch_id !== null) {
            $branchCompanyId = Branch::query()->whereKey($connection->branch_id)->value('company_id');

            if ($branchCompanyId !== null) {
                return (int) $branchCompanyId;
            }
        }

        $defaultCompanyId = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $defaultCompanyId !== null ? (int) $defaultCompanyId : null;
    }

    private function resolveBranchId(MarketplaceConnection $connection, ?int $companyId): int
    {
        if ($connection->branch_id !== null) {
            $branch = Branch::query()->whereKey($connection->branch_id)->first();

            if ($branch === null) {
                throw MarketplaceSyncException::missingBranch($connection);
            }

            if ($companyId !== null && (int) $branch->company_id !== $companyId) {
                throw MarketplaceSyncException::branchCompanyMismatch($connection);
            }

            return (int) $branch->id;
        }

        $query = Branch::query()->orderBy('id');

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        $branchId = $query->value('id');

        if ($branchId === null) {
            throw MarketplaceSyncException::missingBranch($connection);
        }

        return (int) $branchId;
    }

    private function decimalValue(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? number_format((float) $value, 2, '.', '') : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return null;
        }

        $numeric = (float) $trimmed;

        if (! is_finite($numeric)) {
            return null;
        }

        return number_format($numeric, 2, '.', '');
    }

    private function stringValue(mixed $value): ?string
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }
}
