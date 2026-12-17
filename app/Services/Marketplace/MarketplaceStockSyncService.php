<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\Inventory\AvailableToPromiseCalculator;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;

/**
 * Dorong stok produk terpetakan ke marketplace (T6C-MKT-PR2, #1461; ATP & buffer #1619).
 *
 * Stok dihitung dari ATP (Available-to-Promise) per gudang dalam cakupan cabang/perusahaan
 * koneksi: saldo fisik terakhir dikurangi reservasi SO aktif dan reservasi picking WMS aktif
 * (baris SO yang sama didedupe), lalu dijumlahkan lintas gudang memakai BCMath. Buffer
 * pengaman (`safety_buffer_qty`) koneksi dikurangkan SATU KALI dari total lintas gudang;
 * override per pemetaan (termasuk '0.0000') menggantikan buffer koneksi. Nilai pecahan
 * dibulatkan ke bawah menjadi bilangan bulat dan tidak pernah negatif.
 */
class MarketplaceStockSyncService extends AbstractMarketplaceProductPushService
{
    private readonly AvailableToPromiseCalculator $atpCalculator;

    public function __construct(
        MarketplaceSyncLogger $syncLogger,
        MarketplaceAdapterManager $adapters,
        ?AvailableToPromiseCalculator $atpCalculator = null,
    ) {
        parent::__construct($syncLogger, $adapters);
        $this->atpCalculator = $atpCalculator ?? app(AvailableToPromiseCalculator::class);
    }

    /**
     * @return array{total: int, success: int, failed: int, results: list<array<string, mixed>>}
     */
    public function push(MarketplaceConnection $connection, ?int $limit = null): array
    {
        return $this->sync($connection, $limit);
    }

    protected function entityType(): string
    {
        return 'stock';
    }

    protected function valueKey(): string
    {
        return 'stock';
    }

    protected function failureMessage(): string
    {
        return 'Marketplace rejected stock update.';
    }

    /**
     * @param  list<MarketplaceProductMapping>  $mappings
     * @return array<mixed, mixed>
     */
    protected function prepareContext(MarketplaceConnection $connection, array $mappings): array
    {
        $productIds = [];

        foreach ($mappings as $mapping) {
            $productIds[] = (int) $mapping->product_id;
        }

        $productIds = array_values(array_unique($productIds));

        if ($productIds === []) {
            return [];
        }

        $companyId = $this->resolveCompanyId($connection);

        if ($companyId <= 0) {
            return ['connection_buffer' => '0.0000', 'atp' => []];
        }

        $totals = [];

        foreach ($this->warehouseIds($connection, $companyId) as $warehouseId) {
            $warehouseAtp = $this->atpCalculator->availableToPromiseDecimalMap(
                $companyId,
                $warehouseId,
                $productIds,
                [],
            );

            foreach ($productIds as $productId) {
                $totals[$productId] = bcadd(
                    $totals[$productId] ?? '0.0000',
                    $warehouseAtp[$productId] ?? '0.0000',
                    4,
                );
            }
        }

        $connectionBuffer = $connection->getAttribute('safety_buffer_qty');

        return [
            'connection_buffer' => $connectionBuffer !== null ? (string) $connectionBuffer : '0.0000',
            'atp' => $totals,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $context
     */
    protected function valueFor(
        MarketplaceProductMapping $mapping,
        Product $product,
        array $context,
    ): int {
        $atpMap = $context['atp'] ?? [];
        $atpTotal = is_array($atpMap)
            ? (string) ($atpMap[$product->id] ?? '0.0000')
            : '0.0000';
        $effectiveBuffer = $mapping->safety_buffer_qty !== null
            ? (string) $mapping->safety_buffer_qty
            : (string) ($context['connection_buffer'] ?? '0.0000');
        $net = bcsub($atpTotal, bcadd($effectiveBuffer, '0', 4), 4);

        if (bccomp($net, '0.0000', 4) <= 0) {
            return 0;
        }

        return (int) explode('.', $net)[0];
    }

    protected function pushToAdapter(
        MarketplaceAdapter $adapter,
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int|float $value,
    ): bool {
        return $adapter->pushStock($connection, $mapping, (int) $value);
    }

    private function resolveCompanyId(MarketplaceConnection $connection): int
    {
        if ($connection->company_id !== null) {
            return (int) $connection->company_id;
        }

        if ($connection->branch_id !== null) {
            return (int) (Branch::query()->whereKey($connection->branch_id)->value('company_id') ?? 0);
        }

        return (int) (app(CompanyScopeResolver::class)->normalizeCompanyId(null) ?? 0);
    }

    /**
     * @return list<int>
     */
    private function warehouseIds(MarketplaceConnection $connection, int $companyId): array
    {
        $query = Warehouse::query();

        if ($connection->branch_id !== null) {
            $query->where('branch_id', $connection->branch_id);
        } else {
            $query->whereIn(
                'branch_id',
                Branch::query()->select('id')->where('company_id', $companyId),
            );
        }

        $warehouseIds = [];

        foreach ($query->pluck('id') as $id) {
            $warehouseIds[] = (int) $id;
        }

        return $warehouseIds;
    }
}
